<?php

namespace App\Services;

use App\Exceptions\ProblemException;
use App\Models\IdempotencyKey;
use App\Models\Reservation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ReservationService
{
    /**
     * @param  array{resource_id: string, slot_start: string, customer_ref: string}  $data  normalised request
     * @return array{0: array<string, mixed>, 1: bool}  the response body and whether it is a replay
     */
    public function hold(array $data, string $key): array
    {
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($data, $key, $hash) {
                $stored = IdempotencyKey::find($key);
                if ($stored) {
                    return [$this->replay($stored, $hash), true];
                }

                Reservation::where('resource_id', $data['resource_id'])
                    ->where('slot_start', $data['slot_start'])
                    ->where('status', 'held')
                    ->where('held_until', '<=', now())
                    ->update(['status' => 'expired']);

                try {
                    $reservation = Reservation::create($data + [
                        'status' => 'held',
                        'held_until' => now()->addMinutes(config('reservations.hold_minutes')),
                        'version' => 1,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw ProblemException::slotTaken();
                }

                $body = $reservation->refresh()->toApi();
                IdempotencyKey::create(['key' => $key, 'request_hash' => $hash, 'response' => $body, 'created_at' => now()]);

                return [$body, false];
            });
        } catch (UniqueConstraintViolationException) {
            // Another request with the same key committed first; answer from its record.
            return [$this->replay(IdempotencyKey::findOrFail($key), $hash), true];
        }
    }

    public function find(string $id): Reservation
    {
        return Reservation::find($id) ?? throw new ProblemException(404, 'not_found', 'Not found', 'No such reservation.');
    }

    public function confirm(string $id, int $version): Reservation
    {
        $reservation = $this->find($id);

        $changed = Reservation::where('id', $id)
            ->where('version', $version)
            ->where('status', 'held')
            ->where('held_until', '>', now())
            ->update(['status' => 'confirmed', 'version' => $version + 1, 'updated_at' => now()]);

        if ($changed === 1) {
            return $reservation->refresh();
        }

        $reservation->refresh();
        $status = $reservation->effectiveStatus();
        if ($status === 'expired') {
            throw new ProblemException(409, 'hold_expired', 'Hold expired', 'The hold ran out before it was confirmed.');
        }
        if ($status !== 'held') {
            throw new ProblemException(409, 'invalid_state', 'Invalid state', "A {$status} reservation cannot be confirmed.");
        }

        throw new ProblemException(412, 'version_mismatch', 'Version mismatch', 'The reservation changed since it was read.');
    }

    public function cancel(string $id): Reservation
    {
        $reservation = $this->find($id);

        Reservation::where('id', $id)
            ->whereIn('status', ['held', 'confirmed'])
            ->update(['status' => 'cancelled', 'version' => DB::raw('version + 1'), 'updated_at' => now()]);

        return $reservation->refresh();
    }

    /** @return array<string, mixed> */
    private function replay(IdempotencyKey $stored, string $hash): array
    {
        if (! hash_equals($stored->request_hash, $hash)) {
            throw new ProblemException(422, 'idempotency_conflict', 'Idempotency conflict', 'That key was used with a different request.');
        }

        return $stored->response;
    }
}
