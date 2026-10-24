<?php

namespace Features\Monitoring\Infrastructure\Eloquent\Models;

use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Infrastructure\Tenant\Traits\BelongsToOrganizationTrait;

/**
 * A rotation of team members on call: each takes a shift of a day or a week,
 * in turn, from starts_at.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $timezone
 * @property string $rotation daily or weekly
 * @property Carbon $starts_at
 * @property list<string> $participants user ids, in turn order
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

    public function currentUserId(): ?string
    {
        return $this->shifts()[0]['user_id'] ?? null;
    }

    public function currentUser(): ?User
    {
        $id = $this->currentUserId();

        return $id ? User::query()->find($id) : null;
    }
}
