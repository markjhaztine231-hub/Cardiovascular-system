<?php

namespace App\Console\Commands;

use App\Models\AmbulatoryBloodPressureMonitoring;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Diagnosis;
use App\Models\DopplerStudy;
use App\Models\Echocardiogram;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\Provider;
use App\Models\SoapNote;
use App\Models\StressEchocardiogram;
use App\Models\TreadmillTest;
use App\Models\User;
use App\Models\VitalSign;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CreatePatientRecords extends Command
{
    protected $signature = 'clinic:create-patient-records
        {--activate : Make the patient portal accounts Active with one shared temporary password}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Create the 30 clinic patient records with their October consultation history.';

    /**
     * The six cardiologists provisioned by clinic:create-accounts.
     *
     * @var array<int, string>
     */
    private const DOCTOR_EMAILS = [
        'te.jai@cardiovascularcare.site',
        'camilo.aquino@cardiovascularcare.site',
        'desiree.araya@cardiovascularcare.site',
        'nicy.narvas@cardiovascularcare.site',
        'michael.abungan@cardiovascularcare.site',
        'liza.quetulio@cardiovascularcare.site',
    ];

    /**
     * First 20 records are clearance-only visits. The last 10 carry one
     * cardiac study form each (Echo, TMT, Doppler, Stress Echo, or ABPM).
     * Manual Draft is deliberately not used.
     *
     * @var array<int, array{name: string, form?: string, diagnosis?: array{0: string, 1: string}}>
     */
    private const PATIENTS = [
        ['name' => 'Frederick Gonzales'],
        ['name' => 'Giddy Dolotina Jorillo'],
        ['name' => 'John Hendrix'],
        ['name' => 'Emerlunda Mendoza'],
        ['name' => 'Rizza Tarin'],
        ['name' => 'Clint Aguila'],
        ['name' => 'Irma De Guzman'],
        ['name' => 'Erlinda Aguilar'],
        ['name' => 'Von Dela Cruz'],
        ['name' => 'jimson carlos y barutu'],
        ['name' => 'Maria Helen Hipolito'],
        ['name' => 'Noel L. Huerto'],
        ['name' => 'Emer Espinosa'],
        ['name' => 'Imelda Encisco'],
        ['name' => 'Rolando Ricalde'],
        ['name' => 'Patrick Basa'],
        ['name' => 'Mark Joseph Baranda'],
        ['name' => 'Roy Salviejo'],
        ['name' => 'Joseph Del Mundo'],
        ['name' => 'Grace Prades'],
        [
            'name' => 'Liza Colico',
            'form' => 'echo',
            'diagnosis' => ['I11.9', 'Hypertensive heart disease without heart failure'],
        ],
        [
            'name' => 'Lenard De Castro',
            'form' => 'echo',
            'diagnosis' => ['I51.9', 'Mild left ventricular diastolic dysfunction'],
        ],
        [
            'name' => 'renelldelacruz',
            'form' => 'tmt',
            'diagnosis' => ['R07.9', 'Chest pain, rule out coronary artery disease'],
        ],
        [
            'name' => 'Jessica E angeles',
            'form' => 'tmt',
            'diagnosis' => ['R06.09', 'Exercise-induced dyspnea'],
        ],
        [
            'name' => 'Jayson pascual',
            'form' => 'doppler',
            'diagnosis' => ['I34.0', 'Nonrheumatic mitral valve insufficiency, mild'],
        ],
        [
            'name' => 'Rosalinda Baranda',
            'form' => 'doppler',
            'diagnosis' => ['I35.0', 'Nonrheumatic aortic valve stenosis, mild'],
        ],
        [
            'name' => 'Mary Ann Bibon',
            'form' => 'echo',
            'diagnosis' => ['I10', 'Essential hypertension'],
        ],
        [
            'name' => 'Virginia Palacio',
            'form' => 'stress_echo',
            'diagnosis' => ['R07.9', 'Chest pain on exertion'],
        ],
        [
            'name' => 'Marelyn Tan',
            'form' => 'abpm',
            'diagnosis' => ['I10', 'Essential hypertension, uncontrolled'],
        ],
        [
            'name' => 'randy tongco',
            'form' => 'echo',
            'diagnosis' => ['R00.2', 'Palpitations'],
        ],
    ];

    public function handle(): int
    {
        $providers = $this->resolveDoctors();

        if ($providers->isEmpty()) {
            $this->error('None of the six cardiologist accounts were found.');
            $this->line('Run php artisan clinic:create-accounts first, then run this command again.');

            return self::FAILURE;
        }

        $password = null;

        if ($this->option('activate')) {
            $password = $this->secret('Temporary password for all 30 patient portal accounts');

            if ($password === null || strlen(trim($password)) < 8) {
                $this->error('The temporary password must be at least 8 characters.');

                return self::FAILURE;
            }

            $password = trim($password);
        }

        $this->info('Patient records to create or update:');
        $this->table(
            ['Patient', 'Doctor', 'Date', 'Form'],
            collect(self::PATIENTS)->values()->map(function (array $patient, int $index) use ($providers) {
                [$date, $time] = $this->visitSchedule($index);

                return [
                    $patient['name'],
                    $providers[$index % $providers->count()]->user?->name ?? 'Unknown',
                    $date->format('D, M j, Y').' '.$time,
                    $this->formLabel($patient['form'] ?? null) ?? 'Clearance only',
                ];
            })->all(),
        );

        $this->newLine();
        $this->line('All visits fall on a weekday in October 2026.');
        $this->line('20 patients are clearance-only; 10 patients carry a cardiac study form.');
        $this->line('Manual Draft is not included.');

        if ($this->option('activate')) {
            $this->line('Patient portal accounts will be Active and can log in with the temporary password.');
        } else {
            $this->line('Patient records will be created as walk-in accounts without portal access.');
        }

        if (! $this->option('force') && ! $this->confirm('Create or update these records?', true)) {
            $this->warn('Aborted. No records were changed.');

            return self::SUCCESS;
        }

        $created = 0;
        $updated = 0;

        DB::transaction(function () use ($providers, $password, &$created, &$updated): void {
            foreach (self::PATIENTS as $index => $definition) {
                $provider = $providers[$index % $providers->count()];
                [$date, $time] = $this->visitSchedule($index);

                [$patient, $wasCreated] = $this->provisionPatient($definition['name'], $index, $password);
                $wasCreated ? $created++ : $updated++;

                $this->recordVisit($patient, $provider, $definition, $date, $time, $index);
            }

            AuditLog::create([
                'user_id' => null,
                'action' => 'Provisioned patient records via clinic:create-patient-records',
                'description' => '30 patient records prepared: 20 clearance consultations and 10 consultations with cardiac study forms (4 Echo, 2 TMT, 2 Doppler, 1 Stress Echo, 1 ABPM).',
                'ip_address' => null,
                'user_agent' => 'artisan',
            ]);
        });

        $this->newLine();
        $this->info("Done. Patients created: {$created}, updated: {$updated}.");
        $this->line('Each patient has one completed weekday consultation in October 2026.');
        $this->line('The 10 study forms are visible in the patient history and PDF exports.');

        if (! $this->option('activate')) {
            $this->line('The patient accounts are Walk-in Register records and have no portal login.');
        }

        return self::SUCCESS;
    }

    /**
     * @return \Illuminate\Support\Collection<int, Provider>
     */
    private function resolveDoctors()
    {
        $providers = Provider::with('user:id,name,email')
            ->whereHas('user', fn ($query) => $query->whereIn('email', self::DOCTOR_EMAILS))
            ->get()
            ->keyBy(fn (Provider $provider) => mb_strtolower((string) $provider->user?->email));

        return collect(self::DOCTOR_EMAILS)
            ->map(fn (string $email) => $providers->get(mb_strtolower($email)))
            ->filter()
            ->values();
    }

    /**
     * @return array{0: User, 1: bool}
     */
    private function provisionPatient(string $name, int $index, ?string $password): array
    {
        $email = Str::slug($name, '.').'@walkin.clinic.com';
        $user = User::whereEmail($email)->first();
        $created = false;

        if ($user === null) {
            $user = new User();
            $created = true;
        } elseif ($user->role !== 'patient') {
            throw new \RuntimeException("The email {$email} already belongs to a non-patient account.");
        }

        $attributes = [
            'name' => $name,
            'email' => $email,
            'role' => 'patient',
        ];

        if ($created) {
            $attributes['password'] = Hash::make(Str::random(32));
            $attributes['status'] = 'Walk-in Register';
        }

        if ($password !== null) {
            $attributes['password'] = Hash::make($password);
            $attributes['status'] = 'Active';
            $attributes['email_verified_at'] = now();
        }

        $user->forceFill($attributes)->save();

        Patient::updateOrCreate(
            ['user_id' => $user->id],
            [
                'mrn' => 'CVCC-2026-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'date_of_birth' => Carbon::create(1948 + ($index % 30), (($index * 7) % 12) + 1, (($index * 11) % 27) + 1)->toDateString(),
                'sex' => $index % 2 === 0 ? 'Male' : 'Female',
                'blood_type' => ['A+', 'B+', 'O+', 'AB+', 'A-', 'O-'][$index % 6],
                'contact_phone' => '0917'.str_pad((string) (1000000 + ($index * 731)), 7, '0', STR_PAD_LEFT),
                'address' => 'Quezon City, Metro Manila',
                'emergency_contact_name' => 'Family contact',
                'emergency_contact_phone' => '0918'.str_pad((string) (2000000 + ($index * 617)), 7, '0', STR_PAD_LEFT),
                'allergies' => 'None known',
                'insurance_provider' => 'PhilHealth',
                'insurance_id' => 'PH-'.str_pad((string) (100000000 + ($index * 3571)), 12, '0', STR_PAD_LEFT),
            ],
        );

        return [$user, $created];
    }

    /**
     * @param  array{name: string, form?: string, diagnosis?: array{0: string, 1: string}}  $definition
     */
    private function recordVisit(
        User $patientUser,
        Provider $provider,
        array $definition,
        Carbon $date,
        string $time,
        int $index,
    ): void {
        $patient = $patientUser->patient;
        $form = $definition['form'] ?? null;
        $diagnosis = $definition['diagnosis'] ?? null;
        $vitals = $this->vitalsFor($index, $date, $time);

        $appointment = Appointment::updateOrCreate(
            [
                'patient_id' => $patient->id,
                'provider_id' => $provider->id,
                'scheduled_date' => $date->toDateString(),
                'scheduled_time' => $time.':00',
            ],
            [
                'duration_minutes' => 30,
                'service_type' => $form === null ? 'Consultation' : 'Procedure',
                'status' => 'Completed',
                'reason_for_visit' => 'For clearance',
                'notes' => null,
            ],
        );

        $encounter = Encounter::updateOrCreate(
            ['appointment_id' => $appointment->id],
            [
                'patient_id' => $patient->id,
                'provider_id' => $provider->id,
                'encounter_type' => $form ?? 'consultation',
                'status' => 'completed',
                'chief_complaint' => 'For clearance',
                'started_at' => $date->copy()->setTimeFromTimeString($time.':00'),
                'ended_at' => $date->copy()->setTimeFromTimeString($time.':00')->addMinutes(30),
            ],
        );

        SoapNote::updateOrCreate(
            ['encounter_id' => $encounter->id],
            [
                'subjective' => 'Patient reports no chest pain, palpitations, syncope, or exertional dyspnea. Seen for preoperative cardiac clearance.',
                'objective' => $vitals['text'],
                'assessment' => $diagnosis[1] ?? 'For clearance',
                'plan' => $diagnosis === null
                    ? 'Cleared for the planned procedure. No cardiac contraindication. Continue current medications and return if symptoms develop.'
                    : 'Cleared for the planned procedure. Continue current medications. Correlate with the study result and arrange follow-up as needed.',
                'ai_summary' => null,
            ],
        );

        VitalSign::updateOrCreate(
            ['encounter_id' => $encounter->id],
            [
                'temperature_celsius' => $vitals['temperature'],
                'heart_rate_bpm' => $vitals['heart_rate'],
                'blood_pressure_systolic' => $vitals['systolic'],
                'blood_pressure_diastolic' => $vitals['diastolic'],
                'respiratory_rate' => $vitals['respiratory_rate'],
                'oxygen_saturation_percent' => $vitals['oxygen_saturation'],
                'weight_kg' => $vitals['weight'],
                'height_cm' => $vitals['height'],
                'bmi' => $vitals['bmi'],
                'recorded_at' => $date->copy()->setTimeFromTimeString($time.':00'),
            ],
        );

        $encounter->diagnoses()->delete();

        if ($diagnosis !== null) {
            Diagnosis::create([
                'encounter_id' => $encounter->id,
                'icd_code' => $diagnosis[0],
                'description' => $diagnosis[1],
                'is_primary' => true,
                'diagnosed_at' => $date->copy()->setTimeFromTimeString($time.':00'),
            ]);
        }

        $this->recordStudy($encounter, $patient, $form, $date, $time);
    }

    private function recordStudy(Encounter $encounter, Patient $patient, ?string $form, Carbon $date, string $time): void
    {
        $encounter->echocardiogram()?->delete();
        $encounter->treadmillTest()?->delete();
        $encounter->dopplerStudy()?->delete();
        $encounter->stressEcho()?->delete();
        $encounter->abpm()?->delete();

        if ($form === null) {
            return;
        }

        $performedAt = $date->copy()->setTimeFromTimeString($time.':00')->addMinutes(15);
        $age = $patient->date_of_birth?->age ?? 60;

        match ($form) {
            'echo' => Echocardiogram::create([
                'encounter_id' => $encounter->id,
                'lvef_percent' => 60.0,
                'lvfs_percent' => 31.0,
                'lv_mass_grams' => 198.0,
                'tapse_mm' => 20.0,
                'ivs_mm' => 10.0,
                'lvpw_mm' => 10.0,
                'lvidd_mm' => 52.0,
                'lvids_mm' => 36.0,
                'aortic_root_mm' => 32.0,
                'la_diameter_mm' => 37.0,
                'rv_size' => 'Normal',
                'pericardial_effusion' => false,
                'valve_findings' => 'Aortic valve is tricuspid with mild leaflet sclerosis. Mitral and tricuspid valves are unremarkable.',
                'wall_motion' => 'Concentric left ventricular hypertrophy. Normal global systolic function.',
                'notes' => 'Normal left ventricular systolic function. Grade I diastolic relaxation abnormality. No pericardial effusion.',
                'performed_at' => $performedAt,
            ]),
            'tmt' => TreadmillTest::create([
                'encounter_id' => $encounter->id,
                'protocol' => 'Bruce',
                'max_stage' => 3.4,
                'peak_heart_rate_bpm' => 142,
                'peak_bp_systolic' => 176,
                'peak_bp_diastolic' => 92,
                'mets_achieved' => 10.2,
                'exercise_duration_seconds' => 8 * 60,
                'recovery_time_minutes' => 5,
                'st_segment_changes' => 'No significant ST-segment depression or elevation.',
                'arrhythmias' => 'No arrhythmia during exercise or recovery.',
                'symptoms_during_test' => 'Mild fatigue at peak exercise; no chest pain.',
                'reason_for_termination' => 'Achieved 88% of maximum predicted heart rate.',
                'notes' => 'Negative exercise tolerance test. Good functional capacity. Low probability of obstructive coronary artery disease.',
                'performed_at' => $performedAt,
            ]),
            'doppler' => DopplerStudy::create([
                'encounter_id' => $encounter->id,
                'ea_ratio' => 0.85,
                'tissue_doppler_e' => 6.5,
                'tissue_doppler_a' => 9.2,
                'mitral_gradient' => 1.9,
                'aortic_gradient' => 6.0,
                'tricuspid_gradient' => 22.0,
                'pulmonic_gradient' => 4.5,
                'mitral_regurgitation' => 'mild',
                'aortic_regurgitation' => 'none',
                'tricuspid_regurgitation' => 'trivial',
                'valve_findings' => 'E/A 0.85. IVRT 96 ms. DT 238 ms. E/e\' 10.5.',
                'notes' => 'Grade I diastolic dysfunction. Mild mitral regurgitation. Normal pulmonary artery pressure.',
                'performed_at' => $performedAt,
            ]),
            'stress_echo' => StressEchocardiogram::create([
                'encounter_id' => $encounter->id,
                'payload' => [
                    'age' => (string) $age,
                    'sex' => $patient->sex,
                    'findings' => 'Baseline study shows normal left ventricular systolic function. During peak stress, there is no new regional wall motion abnormality and no provoked ischemia.',
                    'conclusion' => 'Negative stress echocardiogram. No inducible myocardial ischemia.',
                    'stages' => [
                        ['stage' => 'Baseline', 'bp' => '128/78', 'hr' => '72', 'ef' => '62%', 'wall_motion' => 'Normal'],
                        ['stage' => 'Low dose', 'bp' => '136/82', 'hr' => '96', 'ef' => '64%', 'wall_motion' => 'Normal'],
                        ['stage' => 'Peak stress', 'bp' => '158/88', 'hr' => '132', 'ef' => '68%', 'wall_motion' => 'Normal'],
                        ['stage' => 'Recovery', 'bp' => '132/80', 'hr' => '82', 'ef' => '63%', 'wall_motion' => 'Normal'],
                    ],
                ],
                'performed_at' => $performedAt,
            ]),
            'abpm' => AmbulatoryBloodPressureMonitoring::create([
                'encounter_id' => $encounter->id,
                'payload' => [
                    'age' => (string) $age,
                    'sex' => $patient->sex,
                    'indication' => 'Evaluation of blood pressure control',
                    'monitor_device' => 'Ambulatory blood pressure monitor',
                    'start_date' => $date->toDateString(),
                    'end_date' => $date->copy()->addDay()->toDateString(),
                    'total_duration' => '24 hours',
                    'day_sbp' => '138',
                    'day_dbp' => '86',
                    'day_hr' => '78',
                    'night_sbp' => '124',
                    'night_dbp' => '74',
                    'night_hr' => '66',
                    'avg_sbp' => '132',
                    'avg_dbp' => '81',
                    'avg_hr' => '74',
                    'systolic_load' => '38',
                    'diastolic_load' => '24',
                    'dipping' => 'Non-dipping pattern',
                    'findings' => 'Average awake BP 138/86 mmHg; average asleep BP 124/74 mmHg. Systolic load 38%.',
                    'interpretation' => 'Stage 1 hypertension with a non-dipping nocturnal pattern.',
                    'recommendations' => 'Continue the current antihypertensive regimen. Reinforce sodium restriction and home BP monitoring.',
                    'conclusion' => 'Mildly uncontrolled hypertension with a non-dipping pattern.',
                ],
                'performed_at' => $performedAt,
            ]),
        };
    }

    /**
     * @return array{0: Carbon, 1: string}
     */
    private function visitSchedule(int $index): array
    {
        $weekdays = $this->octoberWeekdays();
        $slots = ['08:00', '08:30', '09:00', '09:30', '10:00', '10:30', '11:00', '11:30', '13:00', '13:30', '14:00', '14:30', '15:00', '15:30', '16:00'];

        return [
            $weekdays[$index % count($weekdays)]->copy(),
            $slots[$index % count($slots)],
        ];
    }

    /**
     * @return array<int, Carbon>
     */
    private function octoberWeekdays(): array
    {
        $dates = [];
        $cursor = Carbon::create(2026, 10, 1, 0, 0, 0);

        while ($cursor->month === 10) {
            if ($cursor->isWeekday()) {
                $dates[] = $cursor->copy();
            }

            $cursor->addDay();
        }

        return $dates;
    }

    /**
     * @return array<string, mixed>
     */
    private function vitalsFor(int $index, Carbon $date, string $time): array
    {
        $systolic = 110 + (($index * 7) % 36);
        $diastolic = 68 + (($index * 5) % 23);
        $heartRate = 64 + (($index * 3) % 25);
        $respiratoryRate = 14 + ($index % 6);
        $oxygen = 96 + ($index % 4);
        $temperature = 36.4 + (($index % 5) / 10);
        $height = 152 + (($index * 3) % 27);
        $weight = 55 + (($index * 4) % 36);
        $bmi = round($weight / (($height / 100) ** 2), 1);

        return [
            'systolic' => $systolic,
            'diastolic' => $diastolic,
            'heart_rate' => $heartRate,
            'respiratory_rate' => $respiratoryRate,
            'oxygen_saturation' => $oxygen,
            'temperature' => $temperature,
            'height' => $height,
            'weight' => $weight,
            'bmi' => $bmi,
            'text' => "BP: {$systolic}/{$diastolic} mmHg | HR: {$heartRate} bpm | RR: {$respiratoryRate} | Temp: {$temperature} C | SpO2: {$oxygen}%",
            'recorded_at' => $date->copy()->setTimeFromTimeString($time.':00'),
        ];
    }

    private function formLabel(?string $form): ?string
    {
        return match ($form) {
            'echo' => 'Echocardiogram',
            'tmt' => 'Treadmill test (TMT)',
            'doppler' => 'Color Doppler',
            'stress_echo' => 'Stress Echocardiogram',
            'abpm' => 'Ambulatory BP Monitoring',
            default => null,
        };
    }
}
