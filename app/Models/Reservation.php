<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    use HasUuids;

    protected $fillable = ['resource_id', 'slot_start', 'customer_ref', 'status', 'held_until', 'version'];

    protected function casts(): array
    {
        return ['slot_start' => 'datetime', 'held_until' => 'datetime', 'version' => 'integer'];
    }

    /** A hold past its time reads as expired even while the stored row still says held. */
    public function effectiveStatus(): string
    {
        if ($this->status === 'held' && $this->held_until->lte(now())) {
            return 'expired';
        }

        return $this->status;
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        $iso = fn ($time) => $time->copy()->utc()->format('Y-m-d\TH:i:s\Z');

        return [
            'id' => $this->id,
            'resource_id' => $this->resource_id,
            'slot_start' => $iso($this->slot_start),
            'slot_end' => $iso($this->slot_start->copy()->addHour()),
            'customer_ref' => $this->customer_ref,
            'status' => $this->effectiveStatus(),
            'held_until' => $iso($this->held_until),
            'version' => $this->version,
            'created_at' => $iso($this->created_at),
        ];
    }
}
