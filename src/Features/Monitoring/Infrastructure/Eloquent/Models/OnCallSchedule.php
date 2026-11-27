<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * A rotation of team members on call: each takes a shift of a day or a week,
 * in turn, from starts_at. Overrides put someone else on call for a while.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $timezone
 * @property string $rotation daily or weekly
 * @property Carbon $starts_at
 * @property list<string> $participants user ids, in turn order
 * @property string|null $ical_token
 * @property string|null $created_by
 */
class OnCallSchedule extends Model
{
    use BelongsToOrganizationTrait, HasUuids;

    public const array ROTATIONS = ['daily' => 86400, 'weekly' => 604800];

    protected $fillable = ['organization_id', 'name', 'timezone', 'rotation', 'starts_at', 'participants', 'created_by'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'participants' => 'array',
        ];
    }

    public function icalToken(): string
    {
        if ($this->ical_token === null) {
            $this->forceFill(['ical_token' => Str::random(64)])->save();
        }

        return $this->ical_token;
    }

    /**
     * The shift running at the moment, or upcoming shifts: the participant,
     * when it starts and when it ends.
     *
     * @return list<array{user_id: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable}>
     */
    public function shifts(int $count = 1, ?CarbonImmutable $at = null): array
    {
        $participants = array_values($this->participants ?? []);

        if ($participants === []) {
            return [];
        }

        $at ??= CarbonImmutable::now();
        $period = self::ROTATIONS[$this->rotation] ?? self::ROTATIONS['weekly'];
        $start = CarbonImmutable::instance($this->starts_at);
        $index = (int) floor(($at->getTimestamp() - $start->getTimestamp()) / $period);

        $shifts = [];
        for ($i = 0; $i < $count; $i++) {
            $shift = $index + $i;
            $from = $start->addSeconds($shift * $period);
            $shifts[] = [
                'user_id' => $participants[(($shift % count($participants)) + count($participants)) % count($participants)],
                'starts_at' => $from,
                'ends_at' => $from->addSeconds($period),
            ];
        }

        return $shifts;
    }

    public function overrides(): HasMany
    {
        return $this->hasMany(OnCallOverride::class)->orderBy('starts_at');
    }

    /**
     * The current shift and the next ones, with the overrides in place: an
     * override replaces the part of the shifts it covers.
     *
     * @return list<array{user_id: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable, override_id: string|null}>
     */
    public function timeline(int $count = 4, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $shifts = $this->shifts($count, $at);

        if ($shifts === []) {
            return [];
        }

        $end = $shifts[count($shifts) - 1]['ends_at'];
        $overrides = $this->overrides()->where('ends_at', '>', $at)->where('starts_at', '<', $end)->get();

        $rotation = function (CarbonImmutable $from, CarbonImmutable $to) use ($shifts): array {
            $segments = [];

            foreach ($shifts as $shift) {
                $start = $shift['starts_at']->max($from);
                $finish = $shift['ends_at']->min($to);

                if ($start->lt($finish)) {
                    $segments[] = [...$shift, 'starts_at' => $start, 'ends_at' => $finish, 'override_id' => null];
                }
            }

            return $segments;
        };

        $timeline = [];
        $cursor = $shifts[0]['starts_at'];

        foreach ($overrides as $override) {
            $start = CarbonImmutable::instance($override->starts_at)->max($cursor);
            $finish = CarbonImmutable::instance($override->ends_at)->min($end);

            if ($start->gte($finish)) {
                continue;
            }

            array_push($timeline, ...$rotation($cursor, $start));
            $timeline[] = ['user_id' => $override->user_id, 'starts_at' => $start, 'ends_at' => $finish, 'override_id' => $override->id];
            $cursor = $finish;
        }

        // Parts of the current shift that an override already took over and
        // that are over by now are not shown.
        return array_values(array_filter([...$timeline, ...$rotation($cursor, $end)], fn (array $segment) => $segment['ends_at']->gt($at)));
    }

    public function currentUserId(): ?string
    {
        $override = $this->overrides()->where('starts_at', '<=', now())->where('ends_at', '>', now())->first();

        return $override?->user_id ?? ($this->shifts()[0]['user_id'] ?? null);
    }

    public function currentUser(): ?User
    {
        $id = $this->currentUserId();

        return $id ? User::query()->find($id) : null;
    }
}
