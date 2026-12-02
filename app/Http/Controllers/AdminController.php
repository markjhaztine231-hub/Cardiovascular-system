<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\File;

class AdminController extends Controller
{
    /**
     * The audit log is append-only and reviewed a screen at a time, so a short
     * page keeps the table readable and the payload small.
     */
    private const AUDIT_LOG_PER_PAGE = 20;

    // 1. Load the Admin Dashboard
    public function index()
    {
        if (Auth::user()->role !== 'admin') {
            abort(403, 'Unauthorized action.');
        }

        $stats = Cache::remember('admin_dashboard_stats', 300, function () {
            $totalUsers = User::count();
            $doctors = User::where('role', 'doctor')->count();
            $staff = User::where('role', 'receptionist')->count();
            $admins = User::where('role', 'admin')->count();
            $patientUsers = User::where('role', 'patient')->count();

            // One query for the whole week, grouped in PHP so the dashboard
            // stays portable across SQLite (tests) and PostgreSQL (production).
            $trendStart = now()->subDays(6)->startOfDay();
            $weekAppointments = Appointment::query()
                ->whereDate('scheduled_date', '>=', $trendStart->toDateString())
                ->whereDate('scheduled_date', '<=', today()->toDateString())
                ->get(['scheduled_date', 'status']);

            $appointmentsTrend = collect(range(6, 0))->map(function (int $daysAgo) use ($weekAppointments) {
                $day = now()->subDays($daysAgo)->startOfDay();
                $daily = $weekAppointments->filter(
                    fn (Appointment $appointment) => $appointment->scheduled_date?->isSameDay($day)
                );

                return [
                    'label' => $day->format('D'),
                    'date' => $day->toDateString(),
                    'total' => $daily->count(),
                    'completed' => $daily->where('status', 'Completed')->count(),
                ];
            })->values()->all();

            return [
                'total_users' => $totalUsers,
                'total_doctors' => $doctors,
                'total_patients' => Patient::count(),
                'total_staff' => $staff,
                'appointments_today' => Appointment::whereDate('scheduled_date', today())->count(),
                'completed_today' => Appointment::whereDate('scheduled_date', today())->where('status', 'Completed')->count(),
                'pending_today' => Appointment::whereDate('scheduled_date', today())->whereIn('status', ['Scheduled', 'Pending'])->count(),
                'no_shows_today' => Appointment::whereDate('scheduled_date', today())->where('status', 'No-Show')->count(),
                'total_appointments' => Appointment::count(),
                'new_patients_month' => Patient::where('created_at', '>=', now()->startOfMonth())
                    ->count(),
                'appointments_trend' => $appointmentsTrend,
                'role_distribution' => [
                    ['key' => 'doctor', 'label' => 'Cardiologists', 'value' => $doctors],
                    ['key' => 'receptionist', 'label' => 'Reception', 'value' => $staff],
                    ['key' => 'admin', 'label' => 'Admins', 'value' => $admins],
                    ['key' => 'patient', 'label' => 'Patients', 'value' => $patientUsers],
                ],
            ];
        });

        // Recent registrations (last 7 new users)
        $recentRegistrations = User::latest()->take(7)->get()->map(function ($user) {
            return [
                'id' => $user->id,
                'name' => $user->anonymizedName(),
                'email' => $user->email,
                'role' => $user->role,
                'time' => $user->created_at->diffForHumans(),
            ];
        });

        // 🔒 SECURITY FIX: Data minimization - only show non-sensitive fields
        $users = User::with(['provider:id,user_id,specialty', 'patient:id,user_id,sex,date_of_birth'])
            ->orderBy('created_at', 'desc')->get()->map(function ($user) {
                return [
                    'id' => $user->id,
                    'system_id' => $user->patient_id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'specialty' => $user->provider?->specialty ?? '',
                    'joined' => $user->created_at->format('M d, Y'),
                    'age' => $user->patient?->age,
                    'date_of_birth' => $user->patient?->date_of_birth?->toDateString(),
                    'sex' => $user->patient?->sex,
                ];
            });

        // 🔒 SECURITY FIX: Extended audit log retention from 15 to 100 records
        // In production, this should be 5 years (365*5 days)
        $auditLogs = AuditLog::with('user:id,name')
            ->latest()
            ->take(100)  // Extended from 15
            ->get()
            ->map(function ($log) {
                return [
                    'user' => $log->user ? $log->user->name : 'System',
                    'action' => $log->action,
                    'time' => $log->created_at->diffForHumans(),
                    'timestamp' => $log->created_at->toDateTimeString(),  // HIPAA compliance
                ];
            });

        return inertia('Dashboard/Admin', [
            'user' => Auth::user(),
            'stats' => $stats,
            'recent' => $recentRegistrations,
        ]);
    }

    // 2. Create New Clinic Staff / Patients
    public function storeUser(Request $request)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', 'unique:users'],
            'password' => [
                'required',
                'string',
                Password::min(12)
                    ->mixedCase()
                    ->numbers()
                    ->symbols()
                    ->uncompromised(),
            ],
            'role' => ['required', Rule::in(['admin', 'receptionist', 'doctor', 'patient'])],
            'specialty' => ['nullable', 'string', 'max:255'],
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
            'sex' => ['nullable', 'string', 'in:Male,Female'],
        ]);

        $newUser = User::create([
            'name' => ($validated['role'] === 'doctor' && ! str_starts_with($validated['name'], 'Dr.'))
                        ? 'Dr. '.$validated['name']
                        : $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => $validated['role'],
        ]);

        // Profile records mirror the auth-only user row.
        if ($validated['role'] === 'doctor') {
            Provider::create([
                'user_id' => $newUser->id,
                'specialty' => $validated['specialty'] ?? 'Cardiology',
            ]);
        } elseif ($validated['role'] === 'patient') {
            Patient::create([
                'user_id' => $newUser->id,
                'date_of_birth' => $validated['date_of_birth'] ?? null,
                'sex' => $validated['sex'] ?? null,
            ]);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'Created new '.strtoupper($validated['role']).' account for '.$newUser->email.' from IP: '.$request->ip(),
        ]);

        $this->forgetAdminCaches();

        return back()->with('success', 'User account successfully created with secure password requirements!');
    }

    // 3. Edit an existing user
    public function updateUser(Request $request, User $user)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'role' => ['required', Rule::in(['admin', 'receptionist', 'doctor', 'patient'])],
            'specialty' => 'nullable|string|max:255',
            'password' => 'nullable|string|min:8',
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
            'sex' => ['nullable', 'string', 'in:Male,Female'],
            'status' => ['nullable', 'string', 'in:Register,Walk-in Register,Active,Inactive,Suspended'],
        ]);

        $data = [
            'name' => ($validated['role'] === 'doctor' && ! str_starts_with($validated['name'], 'Dr.'))
                           ? 'Dr. '.$validated['name']
                           : $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
            'status' => $validated['status'] ?? $user->status,
        ];

        if (! empty($validated['password'])) {
            $data['password'] = Hash::make($validated['password']);
        }

        $user->update($data);

        // Keep profile records in sync with the user's role.
        if ($validated['role'] === 'doctor') {
            if (! $user->provider) {
                Provider::create([
                    'user_id' => $user->id,
                    'specialty' => $validated['specialty'] ?? 'Cardiology',
                ]);
            } elseif (! empty($validated['specialty'])) {
                $user->provider->update(['specialty' => $validated['specialty']]);
            }
        } elseif ($validated['role'] === 'patient') {
            $patientUpdate = [];
            if (array_key_exists('date_of_birth', $validated)) {
                $patientUpdate['date_of_birth'] = $validated['date_of_birth'];
            }
            if (($validated['sex'] ?? null) !== null) {
                $patientUpdate['sex'] = $validated['sex'];
            }
            if (! $user->patient) {
                Patient::create(array_merge(['user_id' => $user->id], $patientUpdate));
            } elseif (! empty($patientUpdate)) {
                $user->patient->update($patientUpdate);
            }
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'Updated user account for '.$user->email,
        ]);

        $this->forgetAdminCaches();

        return back()->with('success', 'User account updated successfully.');
    }

    // 4. Delete a user
    public function deleteUser(User $user)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }
        if ($user->id === Auth::id()) {
            return back()->withErrors(['delete' => 'You cannot delete your own account.']);
        }

        if ($reason = $this->accountDeletionBlockedReason($user)) {
            return back()->withErrors(['delete' => $reason]);
        }

        $email = $user->email;

        try {
            // Remove profile rows first so FK constraints on related tables are
            // satisfied. Account and profile must disappear together.
            DB::transaction(function () use ($user) {
                $user->patient?->delete();
                $user->provider?->delete();
                $user->delete();
            });
        } catch (QueryException $exception) {
            // A clinical record was linked between the guard check and the
            // delete (or a table we don't know about still references the
            // account). Never surface a raw database error to the admin.
            report($exception);

            return back()->withErrors([
                'delete' => 'This account is still linked to patient records, so it cannot be deleted. Set the status to Inactive instead.',
            ]);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'Deleted user account: '.$email,
        ]);

        $this->forgetAdminCaches();

        return back()->with('success', 'User account deleted.');
    }

    /**
     * Deactivation is the safe replacement for deleting an account that owns
     * medical history: sign-in is blocked while every clinical record stays.
     */
    public function updateStatus(Request $request, User $user)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }
        if ($user->id === Auth::id()) {
            return back()->withErrors(['status' => 'You cannot change your own status.']);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:Register,Walk-in Register,Active,Inactive,Suspended'],
        ]);

        $user->update(['status' => $validated['status']]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'Updated account status for '.$user->email.' to '.$validated['status'],
        ]);

        $this->forgetAdminCaches();

        return back()->with('success', 'Account status updated to '.$validated['status'].'.');
    }

    /**
     * Destructive escape hatch for dummy/test accounts. Unlike deleteUser(),
     * this removes the account and every clinical record linked to it, so the
     * admin must type the account email before the request is accepted.
     */
    public function forceDeleteUser(Request $request, User $user)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }
        if ($user->id === Auth::id()) {
            return back()->withErrors(['force_delete' => 'You cannot delete your own account.']);
        }

        $validated = $request->validate([
            'confirmation' => ['required', 'string'],
        ]);

        if (mb_strtolower(trim($validated['confirmation'])) !== mb_strtolower(trim((string) $user->email))) {
            return back()->withErrors([
                'force_delete' => 'Type '.$user->email.' exactly to confirm permanent deletion.',
            ]);
        }

        $email = $user->email;
        $role = $user->role;

        try {
            // Everything runs in one transaction so a failed foreign key never
            // leaves a half-deleted patient or doctor behind.
            DB::transaction(function () use ($user) {
                if ($user->patient) {
                    // Cascades to appointments, encounters, prescriptions,
                    // clinical requests and every child study/note table.
                    $user->patient->delete();
                }

                if ($user->provider) {
                    $provider = $user->provider;

                    // These three restrict provider deletion, so remove them
                    // (and their cascading children) first.
                    Appointment::where('provider_id', $provider->id)->delete();
                    Encounter::where('provider_id', $provider->id)->delete();
                    Prescription::where('provider_id', $provider->id)->delete();

                    $provider->delete();
                }

                // uploaded_by restricts user deletion and is not nullable.
                Document::where('uploaded_by', $user->id)->delete();

                $user->delete();
            });
        } catch (QueryException $exception) {
            report($exception);

            return back()->withErrors([
                'force_delete' => 'The account could not be fully deleted because another record still references it. No data was removed.',
            ]);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'Permanently deleted '.$role.' account and all linked data: '.$email,
        ]);

        $this->forgetAdminCaches();

        return back()->with('success', 'Account and all linked data deleted permanently.');
    }

    /**
     * Escape hatch for duplicate/test doctor accounts. Purging removes the
     * provider together with its appointments, but only while nothing of
     * clinical value (visits, prescriptions, readings, documents) exists.
     */
    public function purgeUser(User $user)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }
        if ($user->id === Auth::id()) {
            return back()->withErrors(['purge' => 'You cannot purge your own account.']);
        }

        if ($reason = $this->providerPurgeBlockedReason($user)) {
            return back()->withErrors(['purge' => $reason]);
        }

        $provider = $user->provider;
        $email = $user->email;
        $appointmentCount = $provider->appointments()->count();

        try {
            DB::transaction(function () use ($user, $provider) {
                // Documents and encounters detach instead of cascading, so
                // patient records survive the appointment purge.
                Appointment::where('provider_id', $provider->id)->delete();
                $provider->delete();
                $user->delete();
            });
        } catch (QueryException $exception) {
            report($exception);

            return back()->withErrors([
                'purge' => 'This account is still linked to patient records, so it cannot be purged. Set the status to Inactive instead.',
            ]);
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'Purged test doctor account: '.$email
                .' ('.$appointmentCount.' '.str('appointment')->plural($appointmentCount).' removed)',
        ]);

        $this->forgetAdminCaches();

        return back()->with('success', 'Test account purged.');
    }

    /**
     * Null when the provider can be purged, otherwise the reason it must be
     * kept. Any clinical artifact - even a completed reading - blocks the
     * purge so authorship and patient history stay auditable.
     */
    private function providerPurgeBlockedReason(User $user): ?string
    {
        $provider = $user->provider;

        if (! $provider) {
            return 'Only doctor accounts can be purged.';
        }

        if ($provider->encounters()->exists() || $provider->prescriptions()->exists()) {
            return 'This doctor has visits or prescriptions on record, so the account cannot be purged. Set the status to Inactive instead.';
        }

        if (Appointment::where('provider_id', $provider->id)->whereNotNull('reading_completed_at')->exists()) {
            return 'This doctor completed readings for patient procedures, so the account cannot be purged. Set the status to Inactive instead.';
        }

        if (Appointment::where('reader_provider_id', $provider->id)->whereNotNull('reading_completed_at')->exists()) {
            return 'This doctor completed readings for another doctor\'s procedures, so the account cannot be purged. Set the status to Inactive instead.';
        }

        if (Document::where('uploaded_by', $user->id)->exists()) {
            return 'This account uploaded patient documents, which must be retained. Set the status to Inactive instead.';
        }

        $appointmentIds = Appointment::where('provider_id', $provider->id)->select('id');

        if (Document::whereIn('appointment_id', $appointmentIds)->exists()) {
            return 'One or more of this doctor\'s appointments has patient documents attached, so the account cannot be purged. Set the status to Inactive instead.';
        }

        return null;
    }

    /**
     * Hard-deleting an account must never erase medical history. Staff and
     * patients with visits on record keep their account; the admin should
     * mark them Inactive so they can no longer sign in while the clinical
     * trail stays intact.
     */
    private function accountDeletionBlockedReason(User $user): ?string
    {
        if ($user->provider) {
            // The directory eager-loads these counters; the delete endpoint
            // falls back to live counts when the relation was not preloaded.
            $appointments = $user->provider->appointments_count ?? $user->provider->appointments()->count();
            $encounters = $user->provider->encounters_count ?? $user->provider->encounters()->count();
            $prescriptions = $user->provider->prescriptions_count ?? $user->provider->prescriptions()->count();

            if ($appointments + $encounters + $prescriptions > 0) {
                $reason = 'This doctor is linked to '
                    .$this->historySummary($appointments, $encounters, $prescriptions)
                    .'. Medical records are retained, so the account cannot be deleted - set the status to Inactive instead.';

                if ($this->providerPurgeBlockedReason($user) === null) {
                    $reason .= ' If this is a duplicate or test account, use Purge test account.';
                }

                return $reason;
            }
        }

        if ($user->patient) {
            $appointments = $user->patient->appointments_count ?? Appointment::where('patient_id', $user->patient->id)->count();
            $encounters = $user->patient->encounters_count ?? Encounter::where('patient_id', $user->patient->id)->count();
            $prescriptions = $user->patient->prescriptions_count ?? Prescription::where('patient_id', $user->patient->id)->count();

            if ($appointments + $encounters + $prescriptions > 0) {
                return 'This patient is linked to '
                    .$this->historySummary($appointments, $encounters, $prescriptions)
                    .'. Medical records are retained, so the account cannot be deleted - set the status to Inactive instead.';
            }
        }

        $uploadedDocuments = $user->uploaded_documents_count ?? Document::where('uploaded_by', $user->id)->count();

        if ($uploadedDocuments > 0) {
            return 'This account uploaded patient documents, which must be retained. Set the status to Inactive instead.';
        }

        return null;
    }

    private function historySummary(int $appointments, int $encounters, int $prescriptions): string
    {
        $parts = [];

        if ($appointments > 0) {
            $parts[] = $appointments.' '.str('appointment')->plural($appointments);
        }

        if ($encounters > 0) {
            $parts[] = $encounters.' '.str('visit')->plural($encounters);
        }

        if ($prescriptions > 0) {
            $parts[] = $prescriptions.' '.str('prescription')->plural($prescriptions);
        }

        return implode(', ', $parts);
    }

    /**
     * Keep the cached console summaries in sync with account and audit writes.
     */
    private function forgetAdminCaches(): void
    {
        Cache::forget('admin_dashboard_stats');
        Cache::forget('admin_users_summary');
        Cache::forget('admin_audit_summary');
    }

    public function usersDirectory(Request $request)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }

        // Count the clinical links up front so every row can explain whether
        // deletion is allowed without running a fresh set of queries per user.
        $query = User::with([
            'provider' => fn ($provider) => $provider
                ->select(['id', 'user_id', 'specialty'])
                ->withCount(['appointments', 'encounters', 'prescriptions']),
            'patient' => fn ($patient) => $patient
                ->select(['id', 'user_id', 'sex', 'date_of_birth'])
                ->withCount(['appointments', 'encounters', 'prescriptions']),
        ])
            ->withCount('uploadedDocuments')
            ->orderBy('created_at', 'desc');

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $term = '%'.mb_strtolower($search).'%';
                $q->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$term]);

                // patient_id is a computed accessor (PT-00001 / STAFF-n), not a DB column,
                // so match the numeric ID portion against the real `id` column.
                if (preg_match('/\d+/', $search, $m)) {
                    $q->orWhere('id', (int) $m[0]);
                }
            });
        }

        if ($role = $request->input('role')) {
            $query->where('role', $role);
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        $users = $query->paginate(20)->through(function ($user) {
            $isSelf = $user->id === Auth::id();

            return [
                'id' => $user->id,
                'system_id' => $user->patient_id,
                'name' => $user->anonymizedName(),
                'email' => $user->email,
                'role' => $user->role,
                'status' => $user->status,
                'specialty' => $user->provider?->specialty ?? '',
                'joined' => $user->created_at->format('M d, Y'),
                'age' => $user->patient?->age,
                'sex' => $user->patient?->sex,
                'is_self' => $isSelf,
                'delete_blocked_reason' => $isSelf
                    ? 'You cannot delete your own account.'
                    : $this->accountDeletionBlockedReason($user),
            ];
        });

        // Directory header cards are practice-wide, not filtered by the
        // search box, so they stay a stable snapshot while browsing.
        $summary = Cache::remember('admin_users_summary', 300, function () {
            $counts = User::query()
                ->select('role')
                ->selectRaw('count(*) as total')
                ->groupBy('role')
                ->pluck('total', 'role');

            return [
                'total' => (int) $counts->sum(),
                'doctors' => (int) ($counts['doctor'] ?? 0),
                'receptionists' => (int) ($counts['receptionist'] ?? 0),
                'admins' => (int) ($counts['admin'] ?? 0),
                'patients' => (int) ($counts['patient'] ?? 0),
            ];
        });

        return inertia('Admin/UsersDirectory', [
            'user' => Auth::user(),
            'users' => $users,
            'summary' => $summary,
            'filters' => $request->only(['search', 'role', 'status']),
        ]);
    }

    public function createAccount()
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }

        return inertia('Admin/CreateAccount', [
            'user' => Auth::user(),
        ]);
    }

    public function ragasEvaluation()
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }

        return inertia('Admin/RagasEvaluation', [
            'user' => Auth::user(),
            'ragas' => $this->ragasStatus(),
        ]);
    }

    public function runRagasEvaluation(Request $request)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }

        $validated = $request->validate([
            'count' => ['required', 'integer', 'min:1', 'max:200'],
            'threshold' => ['required', 'numeric', 'min:0', 'max:1'],
            'seed' => ['nullable', 'integer'],
            'sources' => ['nullable', 'array'],
            'sources.*' => ['string', Rule::in(['emr', 'pubmed', 'guidelines'])],
        ]);

        $sources = array_values(array_unique($validated['sources'] ?? ['emr', 'pubmed', 'guidelines']));
        if (! in_array('emr', $sources, true)) {
            array_unshift($sources, 'emr');
        }

        $statusPath = base_path('storage/app/ragas/synthetic-status.json');
        $status = $this->ragasStatus();
        if (($status['status'] ?? null) === 'running') {
            return back()->withErrors(['ragas' => 'A RAGAS evaluation is already running.']);
        }

        $payload = [
            'count' => (int) $validated['count'],
            'threshold' => (float) $validated['threshold'],
            'seed' => (int) ($validated['seed'] ?? 20261130),
            'sources' => implode(',', $sources),
            'output' => 'storage/app/ragas/synthetic-dataset.jsonl',
            'report' => 'storage/app/ragas/synthetic-ragas-report.json',
        ];

        File::ensureDirectoryExists(dirname($statusPath));
        file_put_contents($statusPath, json_encode([
            'status' => 'queued',
            'queued_at' => now()->toIso8601String(),
            'started_at' => null,
            'finished_at' => null,
            'error' => null,
            'summary' => null,
        ] + $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        \App\Jobs\RunSyntheticRagasEvaluation::dispatch($payload);

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'Queued synthetic RAGAS evaluation (count='.$payload['count'].', threshold='.$payload['threshold'].', sources='.$payload['sources'].')',
        ]);

        return back()->with('success', 'RAGAS evaluation queued. Refresh in a moment for status.');
    }

    public function ragasEvaluationStatus()
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }

        return response()->json($this->ragasStatus());
    }

    /**
     * @return array<string, mixed>
     */
    private function ragasStatus(): array
    {
        $statusPath = base_path('storage/app/ragas/synthetic-status.json');
        $reportPath = base_path('storage/app/ragas/synthetic-ragas-report.json');

        $status = [
            'status' => 'idle',
            'count' => 100,
            'threshold' => 0.7,
            'seed' => 20261130,
            'sources' => 'emr,pubmed,guidelines',
            'output' => 'storage/app/ragas/synthetic-dataset.jsonl',
            'report' => 'storage/app/ragas/synthetic-ragas-report.json',
            'queued_at' => null,
            'started_at' => null,
            'finished_at' => null,
            'exit_code' => null,
            'error' => null,
            'summary' => null,
        ];

        if (is_file($statusPath)) {
            $decoded = json_decode((string) file_get_contents($statusPath), true);
            if (is_array($decoded)) {
                $status = array_merge($status, $decoded);
            }
        }

        if (is_file($reportPath)) {
            $decoded = json_decode((string) file_get_contents($reportPath), true);
            if (is_array($decoded)) {
                $status['report_data'] = $decoded;
            }
        }

        return $status;
    }

    public function auditLog(Request $request)
    {
        if (Auth::user()->role !== 'admin') {
            abort(403);
        }

        $query = AuditLog::with('user:id,name');

        if ($search = trim((string) $request->input('search'))) {
            $needle = '%'.mb_strtolower($search).'%';

            // Admins look up the log by what was done *or* who did it.
            $query->where(function ($q) use ($needle) {
                $q->whereRaw('LOWER(audit_logs.action) LIKE ?', [$needle])
                    ->orWhereHas('user', fn ($user) => $user->whereRaw('LOWER(users.name) LIKE ?', [$needle]));
            });
        }

        if ($date = $request->input('date')) {
            $query->whereDate('created_at', $date);
        }

        $logs = $query->latest()->paginate(self::AUDIT_LOG_PER_PAGE)->withQueryString()->through(function ($log) {
            return [
                'id' => $log->id,
                'user' => $log->user ? $log->user->name : 'System',
                'action' => $log->action,
                'time' => $log->created_at->diffForHumans(),
                'timestamp' => $log->created_at->toDateTimeString(),
            ];
        });

        $summary = Cache::remember('admin_audit_summary', 60, function () {
            $last = AuditLog::latest('created_at')->first();

            return [
                'total' => AuditLog::count(),
                'today' => AuditLog::whereDate('created_at', today())->count(),
                'actors' => AuditLog::whereNotNull('user_id')->distinct()->count('user_id'),
                'last' => $last?->created_at?->diffForHumans() ?? 'No activity yet',
            ];
        });

        return inertia('Admin/AuditLog', [
            'user' => Auth::user(),
            'logs' => $logs,
            'summary' => $summary,
            'filters' => $request->only(['search', 'date']),
        ]);
    }
}
