<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Http\Middleware\EnsureAdminAccess;
use App\Models\ServiceAreaVote;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin "Area requests": unserved areas ranked by "bring Vooket here" votes,
 * so operations can see where to open next. Guarded by area_requests.view
 * (list, filters) and area_requests.export (CSV) through EnsureAdminAccess.
 */
class AreaRequestController extends BaseController
{
    private const EXPORT_LIMIT = 5000;

    public function __construct(protected AuditService $audit) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);

        if ($filters instanceof JsonResponse) {
            return $filters;
        }

        $page = $this->aggregate($filters)->paginate(min((int) ($filters['per_page'] ?? 25), 200));

        $summary = $this->filtered($filters)
            ->selectRaw('COUNT(*) as total_votes, COUNT(DISTINCT area_key) as areas')
            ->first();

        return $this->success(
            collect($page->items())->map(fn ($row) => $this->present($row))->values(),
            'Area requests retrieved',
            200,
            [
                'pagination' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                ],
                'summary' => [
                    'total_votes' => (int) ($summary->total_votes ?? 0),
                    'areas' => (int) ($summary->areas ?? 0),
                ],
            ],
        );
    }

    /** Distinct states and districts for the filter dropdowns. */
    public function filterOptions(Request $request): JsonResponse
    {
        $state = $request->query('state');

        return $this->success([
            'states' => ServiceAreaVote::query()->whereNotNull('state')->distinct()->orderBy('state')->pluck('state')->values(),
            'districts' => ServiceAreaVote::query()
                ->whereNotNull('district')
                ->when(is_string($state) && $state !== '', fn (Builder $query) => $query->where('state', $state))
                ->distinct()
                ->orderBy('district')
                ->pluck('district')
                ->values(),
        ]);
    }

    public function export(Request $request): StreamedResponse|JsonResponse
    {
        // GET routes only need `view` in EnsureAdminAccess; a download also
        // needs the export right.
        if (! $this->canExport($request->user())) {
            return $this->error('You do not have permission to export area requests.', null, 403);
        }

        $filters = $this->filters($request);

        if ($filters instanceof JsonResponse) {
            return $filters;
        }

        $rows = $this->aggregate($filters)->limit(self::EXPORT_LIMIT)->get()->map(fn ($row) => $this->present($row));

        $this->audit->log(
            action: 'area_requests.exported',
            entityType: 'report',
            description: 'Exported area requests ('.$rows->count().' areas)',
            meta: ['filters' => $filters],
        );

        $filename = 'vooket-area-requests-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Area', 'Locality', 'District', 'State', 'Pincode', 'Votes', 'Unique voters', 'Signed-in voters', 'Food', 'Grocery', 'Ride', 'All services', 'Latitude', 'Longitude', 'First vote', 'Last vote'], ',', '"', '');

            foreach ($rows as $row) {
                fputcsv($output, array_map(self::csvCell(...), [
                    $row['area_label'],
                    $row['locality'],
                    $row['district'],
                    $row['state'],
                    $row['pincode'],
                    $row['votes'],
                    $row['unique_voters'],
                    $row['signed_in_voters'],
                    $row['services']['food'],
                    $row['services']['grocery'],
                    $row['services']['ride'],
                    $row['services']['all'],
                    $row['latitude'],
                    $row['longitude'],
                    $row['first_vote_at'],
                    $row['last_vote_at'],
                ]), ',', '"', '');
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function filters(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'state' => 'nullable|string|max:120',
            'district' => 'nullable|string|max:120',
            'service' => ['nullable', Rule::in(ServiceAreaVote::SERVICES)],
            'search' => 'nullable|string|max:120',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'sort' => ['nullable', Rule::in(['votes', 'last_vote'])],
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        return $validator->validated();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<ServiceAreaVote>
     */
    private function filtered(array $filters): Builder
    {
        return ServiceAreaVote::query()
            ->when($filters['state'] ?? null, fn (Builder $query, string $state) => $query->where('state', $state))
            ->when($filters['district'] ?? null, fn (Builder $query, string $district) => $query->where('district', $district))
            ->when($filters['service'] ?? null, fn (Builder $query, string $service) => $query->where('service', $service))
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('created_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->where('created_at', '<=', $to.' 23:59:59'))
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $like = '%'.$search.'%';
                $query->where(fn (Builder $inner) => $inner
                    ->where('area_label', 'like', $like)
                    ->orWhere('locality', 'like', $like)
                    ->orWhere('district', 'like', $like)
                    ->orWhere('pincode', 'like', $like));
            });
    }

    /**
     * One row per area, most-voted first.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<ServiceAreaVote>
     */
    private function aggregate(array $filters): Builder
    {
        $query = $this->filtered($filters)
            ->select('area_key')
            ->selectRaw('MAX(area_label) as area_label')
            ->selectRaw('MAX(locality) as locality')
            ->selectRaw('MAX(district) as district')
            ->selectRaw('MAX(state) as state')
            ->selectRaw('MAX(pincode) as pincode')
            ->selectRaw('COUNT(*) as votes')
            // Distinct devices/accounts: two accounts voting from one phone count once here.
            ->selectRaw('COUNT(DISTINCT COALESCE(device_hash, voter_key)) as unique_voters')
            ->selectRaw('COUNT(user_id) as signed_in_voters')
            ->selectRaw('AVG(latitude) as latitude')
            ->selectRaw('AVG(longitude) as longitude')
            ->selectRaw('MIN(created_at) as first_vote_at')
            ->selectRaw('MAX(created_at) as last_vote_at')
            ->selectRaw("SUM(CASE WHEN service = 'food' THEN 1 ELSE 0 END) as food_votes")
            ->selectRaw("SUM(CASE WHEN service = 'grocery' THEN 1 ELSE 0 END) as grocery_votes")
            ->selectRaw("SUM(CASE WHEN service = 'ride' THEN 1 ELSE 0 END) as ride_votes")
            ->selectRaw("SUM(CASE WHEN service = 'all' THEN 1 ELSE 0 END) as all_votes")
            ->groupBy('area_key');

        if (($filters['sort'] ?? 'votes') === 'last_vote') {
            return $query->orderByDesc(DB::raw('MAX(created_at)'))->orderBy('area_key');
        }

        return $query->orderByDesc(DB::raw('COUNT(*)'))->orderByDesc(DB::raw('MAX(created_at)'))->orderBy('area_key');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(mixed $row): array
    {
        return [
            'area_key' => $row->area_key,
            'area_label' => $row->area_label,
            'locality' => $row->locality,
            'district' => $row->district,
            'state' => $row->state,
            'pincode' => $row->pincode,
            'votes' => (int) $row->votes,
            'unique_voters' => (int) $row->unique_voters,
            'signed_in_voters' => (int) $row->signed_in_voters,
            'latitude' => round((float) $row->latitude, 6),
            'longitude' => round((float) $row->longitude, 6),
            'first_vote_at' => $row->first_vote_at ? (string) $row->getRawOriginal('first_vote_at') : null,
            'last_vote_at' => $row->last_vote_at ? (string) $row->getRawOriginal('last_vote_at') : null,
            'services' => [
                'food' => (int) $row->food_votes,
                'grocery' => (int) $row->grocery_votes,
                'ride' => (int) $row->ride_votes,
                'all' => (int) $row->all_votes,
            ],
        ];
    }

    /**
     * Super admin, or an admin role (never a vendor/partner role) holding
     * area_requests.export.
     */
    private function canExport(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->hasRole(EnsureAdminAccess::SUPER_ADMIN_ROLE)) {
            return true;
        }

        return $user->roles()
            ->with('permissions:permissions.id,permissions.slug')
            ->get()
            ->filter(fn ($role) => EnsureAdminAccess::isAdminRole($role->slug, (bool) $role->is_system))
            ->flatMap(fn ($role) => $role->permissions->pluck('slug'))
            ->contains('area_requests.export');
    }

    private static function csvCell(mixed $value): mixed
    {
        // Neutralise spreadsheet formula injection from free-text area names.
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
