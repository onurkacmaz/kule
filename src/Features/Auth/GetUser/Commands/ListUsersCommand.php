<?php

namespace Features\Auth\GetUser\Commands;

use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class ListUsersCommand extends Command
{
    protected $signature = 'users:list
        {--search= : Only users whose name or e-mail contains this}
        {--since= : Only users registered since this date, e.g. 2026-10-01 or "7 days ago"}
        {--unverified : Only users who have not verified their e-mail}
        {--limit=50 : How many users to show, newest first; 0 shows all}';

    protected $description = 'List registered users with their organizations and plans';

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($limit === false) {
            $this->error('The limit must be a whole number, 0 or more.');

            return self::FAILURE;
        }

        try {
            $since = $this->option('since') ? CarbonImmutable::parse($this->option('since')) : null;
        } catch (InvalidArgumentException) {
            $this->error("The date {$this->option('since')} could not be read.");

            return self::FAILURE;
        }

        $query = User::query()
            ->when($this->option('search'), function (Builder $query, string $search): void {
                // Case-insensitive on every database, PostgreSQL included.
                $query->where(fn (Builder $query) => $query
                    ->whereLike('name', "%{$search}%")
                    ->orWhereLike('email', "%{$search}%"));
            })
            ->when($since, fn (Builder $query, CarbonImmutable $since) => $query->where('created_at', '>=', $since))
            ->when($this->option('unverified'), fn (Builder $query) => $query->whereNull('email_verified_at'));

        $total = (clone $query)->count();

        if ($total === 0) {
            $this->info('No users found.');

            return self::SUCCESS;
        }

        $users = $query
            ->with(['organizations' => fn ($query) => $query->orderBy('name')->with([
                'subscriptions' => fn (HasMany $query) => $query->whereIn('stripe_status', ['active', 'trialing'])->with('plan'),
            ])])
            ->latest()
            ->latest('id')
            ->when($limit > 0, fn (Builder $query) => $query->limit($limit))
            ->get();

        $this->table(
            ['Registered', 'Name', 'E-mail', 'Verified', 'Organization', 'Plan', 'Organization ID'],
            $users->map(fn (User $user) => [
                $user->created_at->format('Y-m-d H:i'),
                $user->name,
                $user->email,
                $user->email_verified_at ? 'yes' : 'no',
                ...$this->organizationColumns($user->organizations),
            ])->all(),
        );

        $this->info("Showing {$users->count()} of {$total} user(s).");

        return self::SUCCESS;
    }

    /**
     * One line per organization in each of the organization columns.
     *
     * @param  Collection<int, Organization>  $organizations
     * @return array{string, string, string}
     */
    private function organizationColumns(Collection $organizations): array
    {
        if ($organizations->isEmpty()) {
            return ['–', '–', '–'];
        }

        return [
            $organizations->pluck('name')->implode("\n"),
            $organizations->map(fn (Organization $organization) => $organization->subscriptions->first()?->plan?->slug ?? 'none')->implode("\n"),
            $organizations->pluck('id')->implode("\n"),
        ];
    }
}
