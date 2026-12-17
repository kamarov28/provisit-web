<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpsertVisitRequest;
use App\Models\ActionPlan;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerPic;
use App\Models\Principal;
use App\Models\Product;
use App\Models\User;
use App\Models\Visit;
use App\Services\CalendarSyncService;
use App\Services\VisitMutationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class VisitController extends Controller
{
    public function __construct(
        private CalendarSyncService $calendarSync,
        private VisitMutationService $visitMutation
    ) {}

    public function index(Request $request)
    {
        Gate::authorize('viewAny', Visit::class);

        $user = $request->user();
        $canViewAll = in_array(strtolower((string) $user->role), ['admin', 'manager'], true)
            || strcasecmp((string) $user->email, 'marketing@prolabios.com') === 0
            || (bool) $user->can_view_all_visits;

        $query = Visit::with([
            'customer:id,name,customer_code,city,sector',
            'customerPic:id,name,position,phone',
            'primarySalesUser:id,name,email,team,initial',
            'creator:id,name,initial',
            'principalReviews:id,visit_id,principal_id,principal_name_snapshot,exposure_type,opportunity_status,notes',
            'principalReviews.products:id,principal_review_id,product_id,product_catalogue,product_description_snapshot',
            'actionPlans.owner:id,name',
            'auditLogs' => fn ($q) => $q->select('id', 'auditable_type', 'auditable_id', 'user_id', 'action', 'old_values', 'new_values', 'created_at')->latest()->limit(15),
            'auditLogs.user:id,name,initial',
        ])
            ->where('is_archived', false)
            ->orderBy('visit_date', 'desc')
            ->orderBy('start_time', 'asc');

        $this->applyVisibilityScope($query, $user, $canViewAll);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('team') && $request->team !== 'ALL') {
            $query->whereHas('primarySalesUser', function ($q) use ($request) {
                $q->where('team', $request->team);
            });
        }

        $visits = $query->get();

        $statsQuery = Visit::where('is_archived', false);
        $this->applyVisibilityScope($statsQuery, $user, $canViewAll);

        $statusCounts = $statsQuery
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $stats = [
            'total' => (int) $statusCounts->sum(),
            'planned' => (int) ($statusCounts['Planned'] ?? 0),
            'confirmed' => (int) ($statusCounts['Confirmed'] ?? 0),
            'completed' => (int) ($statusCounts['Completed'] ?? 0),
        ];

        return Inertia::render('Visits/Index', [
            'visits' => $visits,
            'stats' => $stats,
            'principals' => fn () => Cache::remember('provisit:master:principals', 900, fn () => Principal::where('is_active', true)
                ->whereHas('products', fn ($q) => $q->where('is_active', true))
                ->select('id', 'name')
                ->orderBy('name')
                ->get()->values()),
            'customers' => [],
            'salesUsers' => fn () => Cache::remember('provisit:master:sales_users', 900, fn () => User::where('is_active', true)
                ->whereIn('role', [
                    'sales',
                    'admin',
                    'manager',
                    'management',
                    'product_specialist',
                    'sales_coordinator',
                ])
                ->select('id', 'name', 'email', 'team', 'initial', 'role')
                ->orderBy('name')
                ->get()->values()),
            'supportMarketingUsers' => fn () => Cache::remember('provisit:master:support_users', 900, fn () => User::where('is_active', true)
                ->whereNotNull('initial')
                ->where('initial', '!=', '')
                ->where('role', '!=', 'sales')
                ->select('id', 'initial', 'name', 'role')
                ->orderBy('id')
                ->get()->values()),
            'filters' => $request->only(['status', 'team', 'search']),
            'calendarIcsUrl' => \Illuminate\Support\Facades\URL::signedRoute('visits.calendar.ics'),
            'sheetsLastSync' => \Illuminate\Support\Facades\Cache::get(\App\Services\GoogleSheetsSyncService::LAST_SYNC_CACHE_KEY),
        ]);
    }

    public function pulse(Request $request)
    {
        Gate::authorize('viewAny', Visit::class);

        $visitMeta = DB::table('visits')
            ->where('is_archived', false)
            ->selectRaw('COUNT(*) as cnt, MAX(updated_at) as max_upd')
            ->first();

        $planMeta = DB::table('action_plans')
            ->selectRaw('COUNT(*) as cnt, MAX(updated_at) as max_upd')
            ->first();

        $signature = sha1(
            ($visitMeta->cnt ?? 0).'|'.($visitMeta->max_upd ?? '').'|'.
            ($planMeta->cnt ?? 0).'|'.($planMeta->max_upd ?? '')
        );

        return response()->json([
            'signature' => $signature,
        ]);
    }
    public function calendarIcs()
    {
        $visits = Visit::with(['primarySalesUser:id,name', 'principalReviews'])
            ->where('is_archived', false)
            ->where('status', '!=', 'Cancelled')
            ->orderBy('visit_date', 'asc')
            ->get();

        $icsContent = $this->calendarSync->buildIcsFeed($visits, 'PROvisit - Jadwal Kunjungan Sales');

        return response($icsContent, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="provisit-calendar.ics"',
        ]);
    }

    public function visitIcs(Visit $visit)
    {
        Gate::authorize('view', $visit);

        $visit->load(['primarySalesUser:id,name', 'principalReviews']);
        $icsContent = $this->calendarSync->buildIcsFeed([$visit], "PROvisit - {$visit->visit_code}");

        return response($icsContent, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$visit->visit_code}.ics\"",
        ]);
    }

    public function customerSearch(\Illuminate\Http\Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $term = addcslashes($q, '%_\\');

        $customers = Customer::where('is_active', true)
            ->where(function ($query) use ($term) {
                $query->where('name', 'like', "%{$term}%")
                      ->orWhere('customer_code', 'like', "%{$term}%");
            })
            ->with(['pics:id,customer_id,name,position,phone,email'])
            ->select('id', 'customer_code', 'name', 'sector', 'sales_initial')
            ->orderBy('name')
            ->limit(15)
            ->get();

        return response()->json($customers);
    }

    public function productSearch(Request $request)
    {
        $validated = $request->validate([
            'principal_id' => 'required|integer|exists:principals,id',
            'q' => 'required|string|min:2|max:100',
            'source' => ['nullable', 'string', Rule::in(['all', 'regular', 'demo'])],
        ]);

        $term = addcslashes(trim($validated['q']), '%_\\');
        $source = $validated['source'] ?? 'all';

        $products = Product::query()
            ->where('principal_id', $validated['principal_id'])
            ->where('is_active', true)
            ->when($source === 'demo', fn ($q) => $q->where('is_demo', true))
            ->when($source === 'regular', fn ($q) => $q->where('is_demo', false))
            ->where(function ($query) use ($term) {
                $query->where('catalogue', 'like', "%{$term}%")
                    ->orWhere('description', 'like', "%{$term}%");
            })
            ->orderBy('catalogue')
            ->limit(20)
            ->get(['id', 'principal_id', 'catalogue', 'name', 'description', 'is_demo', 'demo_status']);

        return response()->json($products);
    }

    public function store(UpsertVisitRequest $request)
    {
        Gate::authorize('create', Visit::class);

        $visit = $this->visitMutation->createVisit(
            $request->validated(),
            $request->user(),
            $request->ip()
        );

        app(\App\Services\GoogleCalendarService::class)->syncVisitEvent($visit);

        return redirect()
            ->route('visits.index')
            ->with('success', "Visit {$visit->visit_code} berhasil disimpan.");
    }

    public function update(UpsertVisitRequest $request, Visit $visit)
    {
        Gate::authorize('update', $visit);

        $this->visitMutation->updateVisit(
            $visit,
            $request->validated(),
            $request->user(),
            $request->ip()
        );

        app(\App\Services\GoogleCalendarService::class)->syncVisitEvent($visit);

        return redirect()
            ->route('visits.index')
            ->with('success', "Visit {$visit->visit_code} berhasil diperbarui.");
    }

    public function reschedule(Request $request, Visit $visit)
    {
        Gate::authorize('update', $visit);

        if (in_array($visit->status, ['Completed', 'Cancelled'], true)) {
            return back()->withErrors([
                'visit_date' => "Visit dengan status {$visit->status} tidak dapat dijadwalkan ulang.",
            ]);
        }

        $validated = $request->validate([
            'visit_date' => 'required|date',
            'start_time' => 'nullable|string|max:8',
        ]);

        $oldDate = $visit->visit_date ? $visit->visit_date->format('Y-m-d') : null;
        $newDate = date('Y-m-d', strtotime($validated['visit_date']));

        $oldTime = $visit->start_time ? substr((string) $visit->start_time, 0, 5) : null;
        $newTime = array_key_exists('start_time', $validated) && $validated['start_time'] !== null
            ? substr(trim((string) $validated['start_time']), 0, 5)
            : $oldTime;

        if ($oldDate === $newDate && $oldTime === $newTime) {
            return redirect()->route('visits.index');
        }

        $this->visitMutation->rescheduleVisit(
            $visit,
            $newDate,
            $newTime,
            $request->user(),
            $request->ip()
        );

        app(\App\Services\GoogleCalendarService::class)->syncVisitEvent($visit->fresh());

        return redirect()
            ->route('visits.index')
            ->with('success', "Jadwal {$visit->visit_code} diperbarui ke {$newDate}".($newTime ? " ({$newTime})" : '').'.');
    }

    public function updateStatus(Request $request, Visit $visit)
    {
        Gate::authorize('update', $visit);

        $validated = $request->validate([
            'status' => [
                'required',
                Rule::in(['Draft', 'Planned', 'Confirmed', 'Completed', 'Cancelled']),
            ],
        ]);

        $oldStatus = $visit->status;
        $newStatus = $validated['status'];

        if ($oldStatus === $newStatus) {
            return redirect()->route('visits.index');
        }

        if ($newStatus === 'Completed') {
            $hasResult = trim((string) $visit->postvisit_result) !== '';
            $hasActionPlan = $visit->actionPlans()->exists();

            if (! $hasResult || ! $hasActionPlan) {
                return back()->withErrors([
                    'status' => 'Untuk mengubah status ke Completed, lengkapi Post-visit Result dan Action Plan terlebih dahulu.',
                ]);
            }
        }

        $this->visitMutation->updateStatus(
            $visit,
            $newStatus,
            $request->user(),
            $request->ip()
        );

        return redirect()
            ->route('visits.index')
            ->with('success', "Status {$visit->visit_code} diubah menjadi {$newStatus}.");
    }

    
    public function quickUpdate(Request $request, Visit $visit)
    {
        Gate::authorize('update', $visit);

        $validated = $request->validate([
            'expected_updated_at' => 'nullable|string',
            'previsit_notes' => 'nullable|string',
            'postvisit_result' => 'nullable|string',
            'action_plans' => 'nullable|array',
            'action_plans.*.id' => 'nullable|integer',
            'action_plans.*.task_description' => 'required|string|max:500',
            'action_plans.*.owner_user_id' => 'nullable|integer|exists:users,id',
            'action_plans.*.due_date' => 'nullable|date',
            'action_plans.*.priority' => 'nullable|string|max:30',
            'action_plans.*.status' => 'nullable|string|max:30',
        ]);

        if (! empty($validated['expected_updated_at']) && $visit->updated_at) {
            if ($visit->updated_at->toISOString() !== $validated['expected_updated_at'] && $visit->updated_at->format('Y-m-d H:i:s') !== $validated['expected_updated_at']) {
                return back()->withErrors([
                    'conflict' => 'Data kunjungan ini baru saja diperbarui oleh user lain. Tutup & buka ulang Quick Edit agar perubahan tidak tertimpa.',
                ]);
            }
        }

        $submitted = collect($validated['action_plans'] ?? [])
            ->filter(fn ($p) => trim((string) ($p['task_description'] ?? '')) !== '')
            ->values();

        if ($visit->status === 'Completed') {
            if (trim((string) ($validated['postvisit_result'] ?? '')) === '' || $submitted->isEmpty()) {
                return back()->withErrors([
                    'postvisit_result' => 'Visit berstatus Completed wajib memiliki Ringkasan Hasil Pertemuan dan minimal 1 Action Plan.',
                ]);
            }
        }

        DB::transaction(function () use ($request, $visit, $validated, $submitted) {
            $visit->update([
                'previsit_notes' => $validated['previsit_notes'] ?? null,
                'postvisit_result' => $validated['postvisit_result'] ?? null,
                'updated_by' => $request->user()?->id,
            ]);

            $keepIds = $submitted->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
            $visit->actionPlans()->whereNotIn('id', $keepIds ?: [0])->delete();

            foreach ($submitted as $planData) {
                $payload = [
                    'task_description' => trim((string) $planData['task_description']),
                    'owner_user_id' => !empty($planData['owner_user_id']) ? (int) $planData['owner_user_id'] : $visit->primary_sales_user_id,
                    'due_date' => !empty($planData['due_date']) ? $planData['due_date'] : null,
                    'priority' => !empty($planData['priority']) ? $planData['priority'] : 'Normal',
                ];

                if (!empty($planData['id'])) {
                    $existing = $visit->actionPlans()->whereKey((int) $planData['id'])->first();
                    if ($existing) {
                        $existing->update($payload);
                        continue;
                    }
                }

                $visit->actionPlans()->create($payload + ['status' => 'Open']);
            }

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'UPDATE',
                'auditable_type' => Visit::class,
                'auditable_id' => $visit->id,
                'old_values' => null,
                'new_values' => ['quick_edit' => 'notes_and_action_plans'],
                'ip_address' => $request->ip(),
            ]);
        });

        return redirect()
            ->route('visits.index')
            ->with('success', "Catatan & Action Plan {$visit->visit_code} diperbarui.");
    }

    public function toggleActionPlan(Request $request, ActionPlan $actionPlan)
    {
        abort_if(! $actionPlan->visit, 404);

        Gate::authorize('update', $actionPlan->visit);

        $newStatus = $this->visitMutation->toggleActionPlan(
            $actionPlan,
            $request->user(),
            $request->ip()
        );

        return redirect()
            ->route('visits.index')
            ->with('success', "Action Plan ditandai {$newStatus}.");
    }

    private function applyVisibilityScope($query, User $user, bool $canViewAll): void
    {
        if ($canViewAll) {
            return;
        }

        $userInitial = strtoupper(trim((string) $user->initial));
        $query->where(function ($q) use ($user, $userInitial) {
            $q->where('primary_sales_user_id', $user->id)
                ->orWhere('created_by', $user->id);

            if ($userInitial !== '') {
                $q->orWhereJsonContains('support_marketing', $userInitial)
                    ->orWhereJsonContains('companion_sales', $userInitial);
            }
        });
    }
}
