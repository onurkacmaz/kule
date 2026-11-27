<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Closure;
use Features\Monitoring\Shared\Enums\MonitorType;
use Illuminate\Validation\Rule;
use Infrastructure\Security\Rules\IpOrCidr;
use Infrastructure\Security\Rules\SafeUrl;
use Infrastructure\Security\Support\UrlGuard;

final class MonitorRules
{
    public const array DNS_RECORD_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS'];

    public const array METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'OPTIONS'];

    /**
     * The whole vocabulary of a browser check. Anything else, `eval` included,
     * is refused: customers can never run their own code.
     */
    public const array BROWSER_STEP_TYPES = ['goto', 'click', 'fill', 'press', 'wait_for_text', 'expect_text', 'expect_url'];

    /**
     * Browser checks are expensive: they never run faster than this, whatever
     * the plan's shortest interval is.
     */
    public const int BROWSER_MIN_INTERVAL_SECONDS = 300;

    /**
     * Validation rules shared by the create and update requests.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $creating, ?MonitorType $type, int $minIntervalSeconds): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $isHeartbeat = $type === MonitorType::HEARTBEAT;
        $isInbound = $type === MonitorType::INBOUND;
        $isHttp = $type === null || $type === MonitorType::HTTP;
        $isBrowser = $type === MonitorType::BROWSER;

        if ($isBrowser) {
            $minIntervalSeconds = max(self::BROWSER_MIN_INTERVAL_SECONDS, $minIntervalSeconds);
        }
        $isApiFlow = $type === MonitorType::API_FLOW;

        $rules = [
            'name' => [$required, 'string', 'max:255'],
            'expected_status' => ['sometimes', 'nullable', 'integer', 'between:100,599'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'timeout_seconds' => ['sometimes', 'integer', 'between:1,30'],
            'interval_seconds' => ['sometimes', 'integer', 'min:'.$minIntervalSeconds, 'max:86400'],
            'failure_threshold' => ['sometimes', 'integer', 'between:1,10'],
            'heartbeat_grace_seconds' => ['sometimes', 'integer', 'between:0,86400'],
            'allowed_ips' => ['sometimes', 'nullable', 'array', 'max:20'],
            'allowed_ips.*' => ['required', 'string', 'distinct', new IpOrCidr],
            'escalation_policy_id' => ['sometimes', 'nullable', 'uuid'],
            'slowdown_alerts' => ['sometimes', 'boolean'],
            // Alerts are held back while this monitor is down.
            'parent_monitor_id' => ['sometimes', 'nullable', 'uuid'],
            'tags' => ['sometimes', 'nullable', 'array', 'max:10'],
            'tags.*' => ['required', 'string', 'max:30', 'regex:/^[\pL\pN][\pL\pN _.-]*$/u'],
            'slo_target' => ['sometimes', 'nullable', 'numeric', 'between:90,99.999'],
            // Null: every region.
            'regions' => ['sometimes', 'nullable', 'array'],
            'regions.*' => ['required', 'string', 'distinct', Rule::in(array_keys(CheckRegions::all()))],
            // Empty or null: the organization's default channels.
            'notification_channel_ids' => ['sometimes', 'nullable', 'array', 'max:25'],
            'notification_channel_ids.*' => ['required', 'uuid', 'distinct'],
        ];

        if ($creating) {
            $rules['type'] = ['sometimes', Rule::enum(MonitorType::class), self::pingAvailable(), self::browserAvailable()];
        }

        if ($type === MonitorType::TCP) {
            $rules['host'] = [$required, 'string', 'max:253', self::host(publicOnly: true)];
            $rules['port'] = [$required, 'integer', 'between:1,65535'];
        }

        if ($type === MonitorType::SMTP) {
            $rules['host'] = [$required, 'string', 'max:253', self::host(publicOnly: true)];
            $rules['port'] = ['sometimes', 'integer', 'between:1,65535'];
            $rules['smtp_security'] = ['sometimes', Rule::in(['none', 'starttls', 'tls'])];
        }

        if ($type === MonitorType::UDP) {
            $rules['host'] = [$required, 'string', 'max:253', self::host(publicOnly: true)];
            $rules['port'] = [$required, 'integer', 'between:1,65535'];
            $rules['udp_payload'] = ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^(?:[0-9A-Fa-f]{2})*$/'];
            $rules['udp_expect'] = ['sometimes', 'nullable', 'string', 'max:512', 'regex:/^(?:[0-9A-Fa-f]{2})*$/'];
        }

        if ($type === MonitorType::GRPC) {
            $rules['host'] = [$required, 'string', 'max:253', self::host(publicOnly: true)];
            $rules['port'] = [$required, 'integer', 'between:1,65535'];
            $rules['grpc_service'] = ['sometimes', 'nullable', 'string', 'max:255'];
            $rules['grpc_tls'] = ['sometimes', 'boolean'];
        }

        if ($type === MonitorType::PING) {
            $rules['host'] = [$required, 'string', 'max:253', self::host(publicOnly: true)];
        }

        if ($type === MonitorType::DNS) {
            $rules['host'] = [$required, 'string', 'max:253', self::host(publicOnly: false)];
            $rules['dns_record_type'] = ['sometimes', Rule::in(self::DNS_RECORD_TYPES)];
            $rules['dns_expected_value'] = ['sometimes', 'nullable', 'string', 'max:255'];
        }

        // Only HTTP monitors have a URL to request.
        if ($isHeartbeat) {
            $rules['heartbeat_max_duration_seconds'] = ['sometimes', 'nullable', 'integer', 'between:1,86400'];
        }

        if ($isBrowser) {
            // The steps the headless browser walks, in order. The runner holds
            // 60 s total; the timeout may only ask for less. Note that a field
            // with `required_if` cannot also be `sometimes`: `sometimes` skips
            // absent fields before the requirement is evaluated.
            $rules['browser_steps'] = [$required, 'array', 'min:1', 'max:15'];
            $rules['browser_steps.*.type'] = ['required', 'string', Rule::in(self::BROWSER_STEP_TYPES)];
            $rules['browser_steps.*.name'] = ['nullable', 'string', 'max:100'];
            $rules['browser_steps.*.url'] = ['nullable', 'string', 'url:http,https', 'max:2048', new SafeUrl, 'required_if:browser_steps.*.type,goto,expect_url'];
            $rules['browser_steps.*.selector'] = ['nullable', 'string', 'max:255', 'required_if:browser_steps.*.type,click,fill'];
            $rules['browser_steps.*.value'] = ['nullable', 'string', 'max:1000', 'required_if:browser_steps.*.type,fill'];
            $rules['browser_steps.*.key'] = ['nullable', 'string', 'max:32', 'required_if:browser_steps.*.type,press', self::validKey()];
            $rules['browser_steps.*.text'] = ['nullable', 'string', 'max:255', 'required_if:browser_steps.*.type,wait_for_text,expect_text'];
            $rules['browser_steps.*.secret'] = ['nullable', 'boolean'];
            $rules['timeout_seconds'] = ['sometimes', 'integer', 'between:5,60'];
        }

        if ($isInbound) {
            $rules['inbound_provider'] = [$required, Rule::in(['sentry', 'grafana', 'datadog', 'generic'])];
            $rules['inbound_secret'] = ['sometimes', 'nullable', 'string', 'max:255'];
        }

        if ($isHttp && ! $isHeartbeat && ! $isInbound) {
            $rules['url'] = [$required, 'string', 'url:http,https', 'max:2048', new SafeUrl];
            $rules['method'] = ['sometimes', Rule::in(self::METHODS)];
            // Null turns the expiration checks off.
            $rules['request_headers'] = ['sometimes', 'nullable', 'array', 'max:20', self::headers()];
            $rules['request_body'] = ['sometimes', 'nullable', 'string', 'max:65535'];
            $rules['request_auth'] = ['sometimes', 'nullable', 'array:type,username,password,token'];
            $rules['request_auth.type'] = ['required_with:request_auth', Rule::in(['basic', 'bearer'])];
            $rules['request_auth.username'] = ['required_if:request_auth.type,basic', 'nullable', 'string', 'max:255'];
            $rules['request_auth.password'] = ['nullable', 'string', 'max:255'];
            $rules['request_auth.token'] = ['nullable', 'string', 'max:2048'];
            $rules['follow_redirects'] = ['sometimes', 'boolean'];
            $rules = [...$rules, ...ResponseAssertions::rules()];
            $rules['assertions.*.target'][] = self::validRegex();
            $rules['degraded_threshold_ms'] = ['sometimes', 'nullable', 'integer', 'between:50,60000'];
            $rules['certificate_alert_days'] = ['sometimes', 'nullable', 'integer', 'between:1,90'];
            $rules['domain_alert_days'] = ['sometimes', 'nullable', 'integer', 'between:1,120'];
        }

        if ($isApiFlow) {
            $rules['steps'] = [$required, 'array', 'min:1', 'max:10'];
            $rules['steps.*.name'] = ['required', 'string', 'max:100'];
            $rules['steps.*.method'] = ['sometimes', Rule::in(self::METHODS)];
            $rules['steps.*.url'] = ['required', 'string', 'max:2048', self::flowUrl()];
            $rules['steps.*.headers'] = ['sometimes', 'nullable', 'array', 'max:20', self::headers()];
            $rules['steps.*.body'] = ['sometimes', 'nullable', 'string', 'max:65535'];
            $rules['steps.*.follow_redirects'] = ['sometimes', 'boolean'];
            $rules['steps.*.expected_status'] = ['sometimes', 'nullable', 'integer', 'between:100,599'];
            $rules['steps.*.extract'] = ['sometimes', 'nullable', 'array', 'max:10'];
            $rules['steps.*.extract.*.name'] = ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.-]+$/'];
            $rules['steps.*.extract.*.from'] = ['required', Rule::in(['json', 'header', 'body_regex'])];
            $rules['steps.*.extract.*.path'] = ['required', 'string', 'max:255', self::extractionRegex()];
            $rules['degraded_threshold_ms'] = ['sometimes', 'nullable', 'integer', 'between:50,60000'];

            foreach (ResponseAssertions::rules() as $attribute => $attributeRules) {
                $rules['steps.*.'.$attribute] = $attributeRules;
            }

            $rules['steps.*.assertions.*.property'] = ['nullable', 'string', 'max:255', 'required_if:steps.*.assertions.*.source,json,header', self::stepAssertionProperty()];
            $rules['steps.*.assertions.*.target'] = ['nullable', 'string', 'max:1000', 'required_unless:steps.*.assertions.*.comparison,exists', self::stepAssertionTarget(), self::stepAssertionRegex()];
        }

        return $rules;
    }

    /**
     * Header names are tokens and values single lines; Host and the
     * hop-by-hop headers are set by the client.
     */
    private static function headers(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            foreach ((array) $value as $name => $header) {
                if (! is_string($name) || ! preg_match('/^[A-Za-z0-9-]{1,100}$/', $name)
                    || in_array(strtolower($name), ['host', 'content-length', 'connection', 'transfer-encoding'], true)) {
                    $fail(__('The header name :name is not allowed.', ['name' => (string) $name]));

                    return;
                }

                if (! is_string($header) || strlen($header) > 2000 || preg_match('/[\r\n]/', $header)) {
                    $fail(__('The value of the :name header is not valid.', ['name' => $name]));

                    return;
                }
            }
        };
    }

    /**
     * Variables are allowed in the path, query, headers and body only. The
     * scheme and host stay fixed so a response cannot redirect the next step
     * to a user-selected authority.
     */
    private static function flowUrl(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $url = (string) $value;
            $rawParts = parse_url($url);
            $authority = is_array($rawParts)
                ? ($rawParts['scheme'] ?? '').'://'.($rawParts['host'] ?? '')
                : '';

            if ($authority === '' || ! in_array(strtolower((string) ($rawParts['scheme'] ?? '')), ['http', 'https'], true)) {
                $fail(__('The :attribute must be a valid URL.'))->translate();

                return;
            }

            if (preg_match('/\{\{|\}\}/', $authority)) {
                $fail(__('Variables may only be used in the URL path, query, headers and body.'));

                return;
            }

            $normalized = preg_replace('/\{\{[^{}]+\}\}/', 'variable', $url) ?? $url;
            $parts = parse_url($normalized);

            if ($parts === false || empty($parts['host']) || ! filter_var($normalized, FILTER_VALIDATE_URL)) {
                $fail(__('The :attribute must be a valid URL.'))->translate();

                return;
            }

            if (! UrlGuard::isAllowed($normalized)) {
                $fail('The :attribute must be a public http(s) URL.')->translate();
            }
        };
    }

    private static function extractionRegex(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $segments = explode('.', $attribute);
            $step = (int) ($segments[2] ?? 0);
            $rule = (int) ($segments[4] ?? 0);

            if (request()->input("steps.{$step}.extract.{$rule}.from") === 'body_regex'
                && @preg_match(ResponseAssertions::pattern((string) $value), '') === false) {
                $fail(__('The regular expression is not valid.'));
            }
        };
    }

    private static function stepAssertionProperty(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $segments = explode('.', $attribute);
            $step = (int) ($segments[2] ?? 0);
            $assertion = (int) ($segments[4] ?? 0);
            $source = request()->input("steps.{$step}.assertions.{$assertion}.source");

            if (in_array($source, ['json', 'header'], true) && trim((string) $value) === '') {
                $fail(__('The :attribute field is required.'))->translate();
            }
        };
    }

    private static function stepAssertionTarget(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $segments = explode('.', $attribute);
            $step = (int) ($segments[2] ?? 0);
            $assertion = (int) ($segments[4] ?? 0);
            $comparison = request()->input("steps.{$step}.assertions.{$assertion}.comparison");

            if ($comparison !== 'exists' && ($value === null || trim((string) $value) === '')) {
                $fail(__('The :attribute field is required.'))->translate();
            }
        };
    }

    private static function stepAssertionRegex(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $segments = explode('.', $attribute);
            $step = (int) ($segments[2] ?? 0);
            $assertion = (int) ($segments[4] ?? 0);

            if (request()->input("steps.{$step}.assertions.{$assertion}.comparison") === 'matches'
                && @preg_match(ResponseAssertions::pattern((string) $value), '') === false) {
                $fail(__('The regular expression is not valid.'));
            }
        };
    }

    /**
     * A host name or an IP address; TCP checks connect to it, so it must be
     * public (SSRF).
     */
    private static function host(bool $publicOnly): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($publicOnly): void {
            $host = strtolower(trim((string) $value));

            if (! filter_var($host, FILTER_VALIDATE_IP) && ! preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
                $fail(__('Enter a host name or an IP address.'));

                return;
            }

            if ($publicOnly && ! UrlGuard::isAllowed("http://{$host}")) {
                $fail(__('The host must be a public address.'));
            }
        };
    }

    private static function pingAvailable(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === MonitorType::PING->value && ! NetworkProbe::pingAvailable()) {
                $fail(__('Ping monitors are not available on this server.'));
            }
        };
    }

    /**
     * Browser monitors need the runner container; without its URL the type is
     * not even offered.
     */
    private static function browserAvailable(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === MonitorType::BROWSER->value && ! BrowserRunnerClient::available()) {
                $fail(__('Browser monitors are not available on this server.'));
            }
        };
    }

    /**
     * The single key a press step sends, with optional modifiers ("Control+a").
     */
    private static function validKey(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $key = (string) $value;

            if (! preg_match('/^(?:(?:Ctrl|Control|Shift|Alt|Meta)\+)*(?:Enter|Tab|Escape|Backspace|Delete|Space|Home|End|PageUp|PageDown|ArrowUp|ArrowDown|ArrowLeft|ArrowRight|F(?:1[0-2]|[1-9])|[a-zA-Z0-9])$/', $key)) {
                $fail(__('The key of a press step is not valid.'));
            }
        };
    }

    private static function validRegex(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $index = (int) explode('.', $attribute)[1];
            $comparison = request()->input("assertions.{$index}.comparison");

            if ($comparison === 'matches' && @preg_match(ResponseAssertions::pattern((string) $value), '') === false) {
                $fail(__('The regular expression is not valid.'));
            }
        };
    }

    /**
     * The shortest interval the organization's plan allows, and the browser
     * floor when the request is for a browser monitor. Requests are also
     * resolved without a tenant (e.g. by the API documentation generator).
     */
    public static function minIntervalSeconds(?Organization $organization, ?MonitorType $type = null): int
    {
        $minimum = $organization
            ? (new MonitoringLimits($organization))->minIntervalSeconds()
            : (int) config('monitoring.defaults.min_interval_seconds', 300);

        if ($type === MonitorType::BROWSER) {
            $minimum = max(self::BROWSER_MIN_INTERVAL_SECONDS, $minimum);
        }

        return $minimum;
    }

    /**
     * @return array<string, string>
     */
    public static function messages(int $minIntervalSeconds): array
    {
        return [
            'interval_seconds.min' => __('Your plan allows checks every :seconds seconds at most.', ['seconds' => $minIntervalSeconds]),
        ];
    }
}
