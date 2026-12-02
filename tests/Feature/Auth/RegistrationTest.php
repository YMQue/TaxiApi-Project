<?php

namespace Tests\Feature\Auth;

use App\Models\CarType;
use App\Models\Driver;
use App\Models\OtpCode;
use App\Models\User;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    /** What verify-otp creates for a phone number nobody has used before. */
    private function freshUser(): User
    {
        return User::create(['name' => 'User', 'phone_number' => '+966500000001']);
    }

    private function driverPayload(array $overrides = []): array
    {
        return $overrides + [
            'name'           => 'Khaled',
            'is_driver'      => true,
            'car_type_id'    => CarType::firstOrFail()->id,
            'license_number' => 'LIC-9001',
            'plate_number'   => 'PLT-9001',
        ];
    }

    public function test_full_otp_flow_logs_in_and_registers_a_rider(): void
    {
        $phone = '+966511111111';

        $this->postJson('/api/auth/send-otp', ['phone_number' => $phone])->assertOk();

        $code = OtpCode::where('phone_number', $phone)->value('code');

        $login = $this->postJson('/api/auth/verify-otp', ['phone_number' => $phone, 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.role', 'rider')
            ->assertJsonPath('data.is_registered', false);

        $token = $login->json('data.access_token');

        $this->withToken($token)
            ->postJson('/api/auth/register', ['name' => 'Ali'])
            ->assertOk()
            ->assertJsonPath('data.role', 'rider');

        $user = User::where('phone_number', $phone)->first();
        $this->assertSame('Ali', $user->name);
        $this->assertFalse($user->is_driver);
        $this->assertNull($user->driver);
    }

    public function test_otp_cannot_be_reused(): void
    {
        $phone = '+966522222222';
        $this->postJson('/api/auth/send-otp', ['phone_number' => $phone]);
        $code = OtpCode::where('phone_number', $phone)->value('code');

        $this->postJson('/api/auth/verify-otp', ['phone_number' => $phone, 'code' => $code])->assertOk();
        $this->postJson('/api/auth/verify-otp', ['phone_number' => $phone, 'code' => $code])->assertStatus(422);
    }

    public function test_wrong_otp_is_rejected_and_phone_gets_blocked_after_three_failures(): void
    {
        $phone = '+966533333333';
        $this->postJson('/api/auth/send-otp', ['phone_number' => $phone]);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/verify-otp', ['phone_number' => $phone, 'code' => '000000'])
                ->assertStatus(422);
        }

        $this->postJson('/api/auth/send-otp', ['phone_number' => $phone])->assertStatus(429);
    }

    public function test_registering_as_driver_creates_a_pending_driver(): void
    {
        $user = $this->freshUser();

        $this->actingAsRider($user)
            ->postJson('/api/auth/register', $this->driverPayload())
            ->assertOk()
            ->assertJsonPath('data.role', 'driver');

        $driver = Driver::where('user_id', $user->id)->first();
        $this->assertNotNull($driver);
        $this->assertSame('pending', $driver->status);
        $this->assertTrue($user->fresh()->is_driver);
    }

    public function test_second_register_call_is_rejected_and_creates_nothing_new(): void
    {
        $user = $this->freshUser();
        $this->actingAsRider($user);

        $this->postJson('/api/auth/register', $this->driverPayload())->assertOk();

        $this->postJson('/api/auth/register', $this->driverPayload([
            'license_number' => 'LIC-9002', 'plate_number' => 'PLT-9002',
        ]))->assertStatus(409);

        $this->assertSame(1, Driver::where('user_id', $user->id)->count());
    }

    public function test_a_registered_rider_cannot_turn_into_a_driver_through_register(): void
    {
        $user = $this->freshUser();
        $this->actingAsRider($user);

        $this->postJson('/api/auth/register', ['name' => 'Sara'])->assertOk();

        $this->postJson('/api/auth/register', $this->driverPayload())->assertStatus(409);

        $this->assertNull(Driver::where('user_id', $user->id)->first());
        $this->assertFalse($user->fresh()->is_driver);
    }

    public function test_register_requires_authentication(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Nobody'])->assertStatus(401);
    }

    public function test_driver_fields_are_required_when_registering_as_driver(): void
    {
        $this->actingAsRider($this->freshUser())
            ->postJson('/api/auth/register', ['name' => 'Khaled', 'is_driver' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['car_type_id', 'license_number', 'plate_number'], 'error');
    }

    public function test_license_and_plate_numbers_must_be_unique(): void
    {
        $this->makeDriver(attrs: ['license_number' => 'LIC-TAKEN', 'plate_number' => 'PLT-TAKEN']);

        $this->actingAsRider($this->freshUser())
            ->postJson('/api/auth/register', $this->driverPayload([
                'license_number' => 'LIC-TAKEN', 'plate_number' => 'PLT-TAKEN',
            ]))
            ->assertStatus(422);
    }
}
