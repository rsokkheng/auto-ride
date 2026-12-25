<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Console\Command;

/**
 * Creates (or resets) the demo accounts App Review signs in with: a passenger
 * and an approved driver with a vehicle and enough wallet balance to go online.
 * Passwords are asked for, never stored in code. Run on the production server:
 *   php artisan app:review-accounts
 */
class CreateReviewAccounts extends Command
{
    protected $signature = 'app:review-accounts
        {--passenger=review.passenger@roteh.app : Passenger email}
        {--driver=review.driver@roteh.app : Driver email}';

    protected $description = 'Create or reset the App Store / Play review demo accounts';

    public function handle(): int
    {
        $password = $this->secret('Password for both review accounts (min 8 characters)');
        if (! is_string($password) || strlen($password) < 8) {
            $this->error('Password must be at least 8 characters.');
            return self::FAILURE;
        }

        $base = [
            'password'                => $password,
            'phone_verified_at'       => now(),
            'onboarding_completed_at' => now(),
            'suspended_at'            => null,
            'city'                    => 'Phnom Penh',
        ];

        $passenger = User::updateOrCreate(['email' => $this->option('passenger')], $base + [
            'name' => 'App Review Passenger', 'role' => 'passenger',
        ]);

        $driver = User::updateOrCreate(['email' => $this->option('driver')], $base + [
            'name'               => 'App Review Driver',
            'role'               => 'driver',
            'approval_status'    => 'approved',
            'approved_at'        => now(),
            'accepts_rides'      => true,
            'accepts_deliveries' => true,
            'wallet_balance'     => max(200000, User::minDriverBalance() * 4),
            'penalty_until'      => null,
        ]);

        Vehicle::firstOrCreate(['user_id' => $driver->id], [
            'license_plate' => 'PP-REVIEW', 'make' => 'Honda', 'model' => 'Dream',
            'year' => 2024, 'type' => 'motorcycle', 'status' => 'active', 'capacity' => 1,
        ]);

        $this->table(['Account', 'Email', 'Id'], [
            ['Passenger', $passenger->email, $passenger->id],
            ['Driver (approved)', $driver->email, $driver->id],
        ]);
        $this->info('Put these emails and the password in App Store Connect → App Review Information.');

        return self::SUCCESS;
    }
}
