<?php

namespace App\Http\Controllers;

use App\Exceptions\ProblemException;
use App\Http\Requests\StoreReservationRequest;
use App\Services\ReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReservationController extends Controller
{
    public function __construct(private readonly ReservationService $reservations) {}

    public function store(StoreReservationRequest $request): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');
        if (! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key)) {
            throw ProblemException::validation(['Idempotency-Key' => ['Send an Idempotency-Key header of 8 to 64 letters, digits, dashes or underscores.']]);
        }

        [$body, $replayed] = $this->reservations->hold($request->normalised(), $key);

        return response()->json($body, $replayed ? 200 : 201, $replayed ? ['Idempotent-Replay' => 'true'] : []);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json($this->reservations->find($id)->toApi());
    }

    public function confirm(Request $request, string $id): JsonResponse
    {
        $header = $request->header('If-Match');
        if ($header === null) {
            throw new ProblemException(428, 'precondition_required', 'Precondition required', 'Send the current version in If-Match.');
        }
        if (! preg_match('/^"?(\d+)"?$/', trim($header), $match)) {
            throw new ProblemException(412, 'version_mismatch', 'Version mismatch', 'If-Match must be the integer version.');
        }

        return response()->json($this->reservations->confirm($id, (int) $match[1])->toApi());
    }

    public function cancel(string $id): JsonResponse
    {
        return response()->json($this->reservations->cancel($id)->toApi());
    }
}
