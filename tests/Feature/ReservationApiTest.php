<?php

namespace Tests\Feature;

use App\Models\Reservation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReservationApiTest extends TestCase
{
    use RefreshDatabase;

    private const SLOT = '2026-06-02T10:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();
        Date::setTestNow('2026-06-01 09:00:00 UTC');
    }

    protected function tearDown(): void
    {
        Date::setTestNow();
        parent::tearDown();
    }

    private function hold(string $key = 'key-00000001', array $overrides = []): TestResponse
    {
        return $this->postJson('/api/reservations', $overrides + [
            'resource_id' => 'room-a',
            'slot_start' => self::SLOT,
            'customer_ref' => 'cust-1',
        ], ['Idempotency-Key' => $key]);
    }

    public function test_a_hold_is_created_with_version_one_and_an_end_time(): void
    {
        $this->hold()->assertCreated()->assertJson([
            'resource_id' => 'room-a',
            'slot_start' => self::SLOT,
            'slot_end' => '2026-06-02T11:00:00Z',
            'status' => 'held',
            'held_until' => '2026-06-01T09:10:00Z',
            'version' => 1,
        ]);
    }

    public function test_replaying_a_key_returns_the_stored_answer_and_creates_nothing(): void
    {
        $first = $this->hold()->assertCreated();
        $replay = $this->hold()->assertOk()->assertHeader('Idempotent-Replay', 'true');

        $this->assertSame($first->json('id'), $replay->json('id'));
        $this->assertSame(1, Reservation::count());
    }

    public function test_equivalent_spellings_of_one_request_replay(): void
    {
        $this->hold();
        $this->hold('key-00000001', ['slot_start' => '2026-06-02T06:00:00-04:00'])->assertOk();
        $this->assertSame(1, Reservation::count());
    }

    public function test_reusing_a_key_with_a_different_body_is_a_conflict(): void
    {
        $this->hold();
        $response = $this->hold('key-00000001', ['customer_ref' => 'someone-else'])->assertStatus(422);

        $response->assertJson(['code' => 'idempotency_conflict']);
        $this->assertStringContainsString('application/problem+json', $response->headers->get('Content-Type'));
    }

    public function test_a_second_key_for_the_same_live_slot_is_slot_taken(): void
    {
        $this->hold();
        $this->hold('key-00000002')->assertStatus(409)->assertJson(['code' => 'slot_taken']);
        $this->assertSame(1, Reservation::count());
    }

    #[DataProvider('invalidRequests')]
    public function test_invalid_requests_are_rejected_with_a_validation_problem(array $overrides): void
    {
        $this->hold('key-00000009', $overrides)->assertStatus(422)->assertJson(['code' => 'validation']);
        $this->assertSame(0, Reservation::count());
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function invalidRequests(): array
    {
        return [
            'off the hour' => [['slot_start' => '2026-06-02T10:30:00Z']],
            'before opening' => [['slot_start' => '2026-06-02T07:00:00Z']],
            'after closing' => [['slot_start' => '2026-06-02T18:00:00Z']],
            'in the past' => [['slot_start' => '2026-05-31T10:00:00Z']],
            'not a date' => [['slot_start' => 'tomorrow']],
            'bad customer reference' => [['customer_ref' => 'has spaces']],
            'bad resource' => [['resource_id' => 'Room A']],
        ];
    }

    public function test_a_missing_or_short_idempotency_key_is_rejected(): void
    {
        $this->postJson('/api/reservations', ['resource_id' => 'room-a', 'slot_start' => self::SLOT, 'customer_ref' => 'c'])
            ->assertStatus(422)->assertJson(['code' => 'validation']);
        $this->hold('short')->assertStatus(422);
    }

    public function test_a_hold_reads_as_expired_and_its_slot_can_be_taken_again(): void
    {
        $id = $this->hold()->json('id');

        Date::setTestNow('2026-06-01 09:10:00 UTC');
        $this->getJson("/api/reservations/{$id}")->assertJson(['status' => 'expired']);

        $this->hold('key-00000002', ['customer_ref' => 'cust-2'])->assertCreated();
        $this->assertSame('expired', Reservation::find($id)->status);
    }

    public function test_confirm_needs_the_current_version(): void
    {
        $id = $this->hold()->json('id');

        $this->postJson("/api/reservations/{$id}/confirm")->assertStatus(428)->assertJson(['code' => 'precondition_required']);
        $this->postJson("/api/reservations/{$id}/confirm", [], ['If-Match' => '7'])->assertStatus(412)->assertJson(['code' => 'version_mismatch']);
        $this->postJson("/api/reservations/{$id}/confirm", [], ['If-Match' => '"1"'])->assertOk()->assertJson(['status' => 'confirmed', 'version' => 2]);
        $this->postJson("/api/reservations/{$id}/confirm", [], ['If-Match' => '2'])->assertStatus(409)->assertJson(['code' => 'invalid_state']);
    }

    public function test_confirming_after_the_hold_ran_out_is_refused(): void
    {
        $id = $this->hold()->json('id');
        Date::setTestNow('2026-06-01 09:10:00 UTC');

        $this->postJson("/api/reservations/{$id}/confirm", [], ['If-Match' => '1'])->assertStatus(409)->assertJson(['code' => 'hold_expired']);
    }

    public function test_cancel_frees_the_slot_and_is_idempotent(): void
    {
        $id = $this->hold()->json('id');

        $this->postJson("/api/reservations/{$id}/cancel")->assertOk()->assertJson(['status' => 'cancelled', 'version' => 2]);
        $this->postJson("/api/reservations/{$id}/cancel")->assertOk()->assertJson(['status' => 'cancelled', 'version' => 2]);
        $this->hold('key-00000002', ['customer_ref' => 'cust-2'])->assertCreated();
    }

    public function test_an_unknown_reservation_is_a_not_found_problem(): void
    {
        $this->getJson('/api/reservations/00000000-0000-0000-0000-000000000000')->assertStatus(404)->assertJson(['code' => 'not_found']);
        $this->getJson('/api/nowhere')->assertStatus(404)->assertJson(['code' => 'not_found']);
    }

    public function test_a_wrong_method_is_a_method_not_allowed_problem(): void
    {
        $response = $this->getJson('/api/reservations')->assertStatus(405)->assertJson(['code' => 'method_not_allowed']);

        $this->assertStringContainsString('application/problem+json', $response->headers->get('Content-Type'));
    }

    public function test_the_database_itself_refuses_a_second_live_row_for_a_slot(): void
    {
        $this->hold();

        $this->expectException(UniqueConstraintViolationException::class);
        Reservation::create([
            'resource_id' => 'room-a', 'slot_start' => '2026-06-02 10:00:00', 'customer_ref' => 'direct',
            'status' => 'confirmed', 'held_until' => now()->addMinutes(10), 'version' => 1,
        ]);
    }

    public function test_cancelled_and_expired_rows_do_not_block_the_slot(): void
    {
        foreach (['cancelled', 'expired', 'cancelled'] as $status) {
            Reservation::create([
                'resource_id' => 'room-a', 'slot_start' => '2026-06-02 10:00:00', 'customer_ref' => 'old',
                'status' => $status, 'held_until' => now(), 'version' => 1,
            ]);
        }

        $this->hold()->assertCreated();
        $this->assertSame(4, Reservation::count());
    }
}
