<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CreateClinicAccounts extends Command
{
    protected $signature = 'clinic:create-accounts
        {--force : Skip the confirmation prompt}';

    protected $description = 'Provision the clinic cardiologist, administrator and receptionist accounts.';

    /**
     * Doctors are provisioned as providers so they can own appointments,
     * encounters and prescriptions. Emails use the clinic domain.
     *
     * @var array<int, array{name: string, email: string}>
     */
    private const DOCTORS = [
        ['name' => 'Dr. Te Jai', 'email' => 'te.jai@cardiovascularcare.site'],
        ['name' => 'Dr. Camilo Oliver B. Aquino', 'email' => 'camilo.aquino@cardiovascularcare.site'],
        ['name' => 'Dr. Desiree Afago-Araya', 'email' => 'desiree.araya@cardiovascularcare.site'],
        ['name' => 'Dr. Nicy Narvas', 'email' => 'nicy.narvas@cardiovascularcare.site'],
        ['name' => 'Dr. Michael Abungan', 'email' => 'michael.abungan@cardiovascularcare.site'],
        ['name' => 'Dr. Liza Quetulio', 'email' => 'liza.quetulio@cardiovascularcare.site'],
    ];

    private const ADMIN = [
        'name' => 'Clinic Administrator',
        'email' => 'aicardiovascularcare@gmail.com',
    ];

    private const RECEPTIONIST = [
        'name' => 'Clinic Receptionist',
        'email' => 'heart.cvcc@gmail.com',
    ];

    public function handle(): int
    {
        $this->info('Clinic staff account provisioning');
        $this->line('Passwords are entered hidden and are never stored in the repository.');
        $this->newLine();

        $headPassword = $this->secret('Password for the 6 cardiologist accounts');
        if (! $this->validPassword($headPassword)) {
            return self::FAILURE;
        }

        $adminPassword = $this->secret('Password for the admin account ('.self::ADMIN['email'].')');
        if (! $this->validPassword($adminPassword)) {
            return self::FAILURE;
        }

        $receptionPassword = $this->secret('Password for the receptionist account ('.self::RECEPTIONIST['email'].')');
        if (! $this->validPassword($receptionPassword)) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->warnIfWeak('Admin password', $adminPassword);
        $this->warnIfWeak('Receptionist password', $receptionPassword);
        $this->warnIfWeak('Cardiologist password', $headPassword);

        $this->table(
            ['Name', 'Email', 'Role'],
            collect(self::DOCTORS)
                ->map(fn (array $doctor) => [$doctor['name'], $doctor['email'], 'doctor'])
                ->push([self::ADMIN['name'], self::ADMIN['email'], 'admin'])
                ->push([self::RECEPTIONIST['name'], self::RECEPTIONIST['email'], 'receptionist'])
                ->all(),
        );

        if (! $this->option('force') && ! $this->confirm('Create or update these accounts?', true)) {
            $this->warn('Aborted. No accounts were changed.');

            return self::SUCCESS;
        }

        $created = 0;
        $updated = 0;

        DB::transaction(function () use ($headPassword, $adminPassword, $receptionPassword, &$created, &$updated): void {
            foreach (self::DOCTORS as $doctor) {
                [$user, $wasCreated] = $this->provision(
                    $doctor['name'],
                    $doctor['email'],
                    'doctor',
                    $headPassword,
                );

                Provider::firstOrCreate(
                    ['user_id' => $user->id],
                    ['specialty' => 'Cardiology', 'credentials' => 'MD'],
                );

                $wasCreated ? $created++ : $updated++;
            }

            [$admin, $adminCreated] = $this->provision(
                self::ADMIN['name'],
                self::ADMIN['email'],
                'admin',
                $adminPassword,
            );
            $adminCreated ? $created++ : $updated++;

            [$receptionist, $receptionistCreated] = $this->provision(
                self::RECEPTIONIST['name'],
                self::RECEPTIONIST['email'],
                'receptionist',
                $receptionPassword,
            );
            $receptionistCreated ? $created++ : $updated++;

            AuditLog::create([
                'user_id' => null,
                'action' => 'Provisioned clinic accounts via clinic:create-accounts',
                'description' => 'Staff accounts created/updated: '
                    .collect(self::DOCTORS)->pluck('email')->push(self::ADMIN['email'], self::RECEPTIONIST['email'])->implode(', '),
                'ip_address' => null,
                'user_agent' => 'artisan',
            ]);
        });

        $this->newLine();
        $this->info("Done. Created: {$created}, updated: {$updated}.");
        $this->line('All accounts are Active and can log in immediately.');
        $this->line('Doctors were linked to a Cardiology provider profile.');

        return self::SUCCESS;
    }

    /**
     * @return array{0: User, 1: bool} The user and whether it was newly created.
     */
    private function provision(string $name, string $email, string $role, string $password): array
    {
        $user = User::whereEmail($email)->first();
        $created = false;

        if ($user === null) {
            $user = new User();
            $created = true;
        }

        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => $role,
            'status' => 'Active',
            'email_verified_at' => now(),
        ])->save();

        return [$user, $created];
    }

    private function validPassword(?string $password): bool
    {
        if ($password === null || trim($password) === '') {
            $this->error('A password is required. Re-run the command and enter all three passwords.');

            return false;
        }

        if (strlen($password) < 8) {
            $this->error('Passwords must be at least 8 characters.');

            return false;
        }

        return true;
    }

    private function warnIfWeak(string $label, string $password): void
    {
        $missing = [];

        if (strlen($password) < 12) {
            $missing[] = 'at least 12 characters';
        }
        if (! preg_match('/[a-z]/', $password)) {
            $missing[] = 'a lowercase letter';
        }
        if (! preg_match('/[A-Z]/', $password)) {
            $missing[] = 'an uppercase letter';
        }
        if (! preg_match('/[0-9]/', $password)) {
            $missing[] = 'a number';
        }
        if (! preg_match('/[^A-Za-z0-9]/', $password)) {
            $missing[] = 'a symbol';
        }

        if ($missing !== []) {
            $this->warn("WARNING: {$label} does not meet the app's create-account policy (missing ".implode(', ', $missing).').');
        }
    }
}
