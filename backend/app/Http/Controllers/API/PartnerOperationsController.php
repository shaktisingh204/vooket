<?php

namespace App\Http\Controllers\API;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\Role;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Driver / delivery partner self-service: per-ride earnings, support tickets
 * (reusing the shared support ticket model) and registering for the second
 * fleet role (a driver who also delivers, or vice versa).
 */
class PartnerOperationsController extends BaseController
{
    public const SUPPORT_CATEGORIES = ['payout', 'wallet', 'order_issue', 'ride_issue', 'account', 'documents', 'safety', 'app_issue', 'other'];

    public function __construct(private WalletService $walletService) {}

    // ----------------------------------------------------- driver earnings

    public function driverRideEarnings(Request $request): JsonResponse
    {
        $driver = Driver::where('user_id', $request->user()->id)->first();

        if (! $driver) {
            return $this->error('Driver profile not found', null, 404);
        }

        // Same periods as the delivery partner earnings list (today / week / month / all).
        $period = $request->string('period')->toString();

        $earnings = DriverEarning::where('driver_id', $driver->id)
            ->when($period === 'today', fn ($query) => $query->whereDate('created_at', today()))
            ->when($period === 'week', fn ($query) => $query->where('created_at', '>=', now()->startOfWeek()))
            ->when($period === 'month', fn ($query) => $query->where('created_at', '>=', now()->startOfMonth()))
            ->with('ride:id,ride_number,pickup_address,destination_address,distance_km,duration_min,payment_method,status,trip_completed_at,created_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));

        $rows = $earnings->getCollection()->map(fn (DriverEarning $e) => [
            'id' => $e->id,
            'ride_id' => $e->ride_id,
            'ride_number' => $e->ride?->ride_number,
            'created_at' => $e->created_at?->toIso8601String(),
            'pickup' => $e->ride?->pickup_address,
            'drop' => $e->ride?->destination_address,
            'distance_km' => $e->ride?->distance_km !== null ? (float) $e->ride->distance_km : null,
            'duration_min' => $e->ride?->duration_min,
            'payment_method' => $e->ride?->payment_method,
            'trip_fare' => (float) $e->trip_fare,
            'commission' => (float) $e->commission_amount,
            'earning' => (float) $e->earning_amount,
            'status' => $e->status,
        ])->values();

        return $this->success($rows, 'Ride earnings retrieved', 200, [
            'pagination' => [
                'current_page' => $earnings->currentPage(),
                'last_page' => $earnings->lastPage(),
                'per_page' => $earnings->perPage(),
                'total' => $earnings->total(),
            ],
        ]);
    }

    // ------------------------------------------------------ support tickets

    public function supportIndex(Request $request): JsonResponse
    {
        $tickets = SupportTicket::where('user_id', $request->user()->id)
            ->where('ticket_type', $this->ticketType($request))
            ->latest()
            ->paginate(min(max($request->integer('per_page', 15), 1), 50));

        $tickets->getCollection()->transform(fn (SupportTicket $t) => $this->presentTicket($t));

        return $this->success($tickets);
    }

    public function supportStore(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'subject' => 'required|string|max:255',
            'description' => 'required|string|max:5000',
            'category' => 'sometimes|in:'.implode(',', self::SUPPORT_CATEGORIES),
            'priority' => 'sometimes|in:low,normal,high,urgent',
            'reference_id' => 'sometimes|nullable|integer',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $type = $this->ticketType($request);

        $ticket = DB::transaction(function () use ($request, $data, $type) {
            $ticket = SupportTicket::create([
                'ticket_number' => 'TKT_'.strtoupper(Str::random(10)),
                'user_id' => $request->user()->id,
                'ticket_type' => $type,
                'subject' => $data['subject'],
                'description' => $data['description'],
                'priority' => $data['priority'] ?? 'normal',
                'status' => 'open',
                'reference_id' => $data['reference_id'] ?? null,
                'reference_type' => ($data['reference_id'] ?? null) ? ($type === 'driver' ? 'ride' : 'order') : null,
                'meta' => ['category' => $data['category'] ?? 'other', 'raised_by' => $type],
            ]);

            SupportMessage::create([
                'ticket_id' => $ticket->id,
                'user_id' => $request->user()->id,
                'message' => $data['description'],
                'is_internal' => false,
                'is_from_customer' => true,
            ]);

            return $ticket;
        });

        return $this->success($this->presentTicket($ticket), 'Support ticket created', 201);
    }

    public function supportShow(Request $request, int $id): JsonResponse
    {
        $ticket = $this->ownTicket($request, $id);

        if (! $ticket) {
            return $this->error('Ticket not found', null, 404);
        }

        $data = $this->presentTicket($ticket);
        $data['messages'] = $ticket->messages()
            ->where('is_internal', false)
            ->orderBy('created_at')
            ->get(['id', 'user_id', 'message', 'is_from_customer', 'created_at']);

        return $this->success($data);
    }

    public function supportMessage(Request $request, int $id): JsonResponse
    {
        $ticket = $this->ownTicket($request, $id);

        if (! $ticket) {
            return $this->error('Ticket not found', null, 404);
        }

        if (in_array($ticket->status, ['closed', 'resolved', 'rejected'], true)) {
            return $this->error('This ticket is closed', null, 422);
        }

        $validator = Validator::make($request->all(), ['message' => 'required|string|max:2000']);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $message = SupportMessage::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'message' => $validator->validated()['message'],
            'is_internal' => false,
            'is_from_customer' => true,
        ]);

        return $this->success($message->only(['id', 'user_id', 'message', 'is_from_customer', 'created_at']), 'Message sent', 201);
    }

    private function ticketType(Request $request): string
    {
        return $request->is('api/v1/driver/*') ? 'driver' : 'delivery';
    }

    private function ownTicket(Request $request, int $id): ?SupportTicket
    {
        return SupportTicket::where('user_id', $request->user()->id)
            ->where('ticket_type', $this->ticketType($request))
            ->find($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentTicket(SupportTicket $ticket): array
    {
        return [
            'id' => $ticket->id,
            'ticket_number' => $ticket->ticket_number,
            'subject' => $ticket->subject,
            'description' => $ticket->description,
            'category' => $ticket->meta['category'] ?? null,
            'priority' => $ticket->priority,
            'status' => $ticket->status,
            'reference_id' => $ticket->reference_id,
            'reference_type' => $ticket->reference_type,
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
        ];
    }

    // ------------------------------------------------ second fleet role

    /**
     * A signed-in driver registers as a delivery partner (or a delivery
     * partner as a driver) on the same account. The new profile starts
     * pending and goes through the normal admin KYC review; no admin action
     * is needed to link the accounts.
     */
    public function addRole(Request $request): JsonResponse
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'role' => 'required|in:driver,delivery_partner',
            'vehicle_type_id' => 'required_if:role,driver|nullable|exists:vehicle_types,id',
            'vehicle_type' => 'required_if:role,delivery_partner|nullable|in:car,bike,scooter,bicycle',
            'service_types' => 'required_if:role,delivery_partner|nullable|array|min:1',
            'service_types.*' => 'in:food,grocery',
            'zone_id' => 'sometimes|nullable|exists:zones,id',
            'vehicle_number' => 'sometimes|nullable|string|max:20',
            'vehicle_model' => 'sometimes|nullable|string|max:100',
            'vehicle_color' => 'sometimes|nullable|string|max:50',
            'license_number' => 'sometimes|nullable|string|max:50',
            'license_expiry' => 'sometimes|nullable|date|after:today',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $roleSlug = $data['role'];

        if (! $user->hasRole('driver') && ! $user->hasRole('delivery_partner')) {
            return $this->error('Only registered drivers or delivery partners can add a fleet role.', null, 403);
        }

        $existing = $roleSlug === 'driver'
            ? Driver::where('user_id', $user->id)->exists()
            : DeliveryPartner::where('user_id', $user->id)->exists();

        if ($existing || $user->hasRole($roleSlug)) {
            return $this->error('You are already registered for this role.', null, 409);
        }

        // Re-use the vehicle/KYC already on file for the other role.
        $source = Driver::where('user_id', $user->id)->first() ?? DeliveryPartner::where('user_id', $user->id)->first();

        $profile = DB::transaction(function () use ($user, $data, $roleSlug, $source) {
            $role = Role::firstOrCreate(['slug' => $roleSlug], ['name' => Str::headline($roleSlug)]);
            $user->roles()->syncWithoutDetaching([$role->id]);

            $this->walletService->ensureWallet($user, $roleSlug);

            $fields = [
                'user_id' => $user->id,
                'status' => 'pending',
                'vehicle_number' => $data['vehicle_number'] ?? $source?->vehicle_number,
                'vehicle_model' => $data['vehicle_model'] ?? $source?->vehicle_model,
                'vehicle_color' => $data['vehicle_color'] ?? $source?->vehicle_color,
                'license_number' => $data['license_number'] ?? $source?->license_number,
                'license_expiry' => $data['license_expiry'] ?? $source?->license_expiry,
                'aadhar_number' => $source?->aadhar_number,
                'bank_account_name' => $source?->bank_account_name,
                'bank_account_number' => $source?->bank_account_number,
                'bank_ifsc' => $source?->bank_ifsc,
                'bank_name' => $source?->bank_name,
                'is_online' => false,
                'is_busy' => false,
            ];

            if ($roleSlug === 'driver') {
                return Driver::create(array_merge($fields, [
                    'vehicle_type_id' => $data['vehicle_type_id'] ?? null,
                    'is_verified' => false,
                ]));
            }

            $types = array_values(array_unique($data['service_types'] ?? ['food']));

            return DeliveryPartner::create(array_merge($fields, [
                'vehicle_type' => $data['vehicle_type'] ?? 'bike',
                'service_type' => $types[0],
                'service_types' => $types,
                'current_zone_id' => $data['zone_id'] ?? null,
            ]));
        });

        return $this->success([
            'user' => $user->fresh()->load('roles'),
            'role' => $roleSlug,
            'profile' => $profile->fresh(),
        ], 'Application submitted for the new role. We will review it shortly.', 201);
    }

    /**
     * Partner: update the set of verticals served (food / grocery).
     */
    public function updateServiceTypes(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'service_types' => 'required|array|min:1',
            'service_types.*' => 'in:food,grocery',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $partner = DeliveryPartner::where('user_id', $request->user()->id)->first();

        if (! $partner) {
            return $this->error('Delivery partner profile not found', null, 404);
        }

        if ($partner->is_busy) {
            return $this->error('Finish your active delivery before changing services.', null, 422);
        }

        $partner->update(['service_types' => array_values(array_unique($validator->validated()['service_types']))]);

        return $this->success(['service_type' => $partner->service_type, 'service_types' => $partner->serviceTypes()], 'Services updated');
    }

    /**
     * Roles and profile status for each fleet role this account holds.
     */
    public function fleetRoles(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $driver = Driver::where('user_id', $user->id)->first();
        $partner = DeliveryPartner::where('user_id', $user->id)->first();

        return $this->success([
            'driver' => $driver ? ['id' => $driver->id, 'status' => $driver->status] : null,
            'delivery_partner' => $partner ? ['id' => $partner->id, 'status' => $partner->status, 'service_types' => $partner->serviceTypes()] : null,
        ]);
    }
}
