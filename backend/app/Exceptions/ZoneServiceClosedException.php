<?php

namespace App\Exceptions;

use App\Models\ZoneServiceClosure;
use App\Services\Maps\ZoneClosureService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Raised when a customer tries to order (cart, checkout, order placement or
 * ride request) a service an admin has temporarily paused in the zone.
 *
 * The message is the customer-facing sentence ("Temporarily unavailable in
 * your area: Festival. Expected back 25 Nov, 6:00 PM.") and the response also
 * carries a machine-readable `code` and the `closure` details so clients can
 * render the closed state.
 */
class ZoneServiceClosedException extends RuntimeException
{
    public const CODE = 'SERVICE_TEMPORARILY_CLOSED';

    /**
     * @param  array<string, mixed>  $closure
     */
    public function __construct(public readonly array $closure)
    {
        parent::__construct((string) ($closure['customer_message'] ?? 'This service is temporarily unavailable in your area.'));
    }

    public static function for(ZoneServiceClosure $closure): self
    {
        return new self(app(ZoneClosureService::class)->payload($closure));
    }

    /**
     * Standard API error envelope plus the closure details.
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $this->getMessage(),
            'errors' => null,
            'code' => self::CODE,
            'closure' => $this->closure,
        ], 422);
    }
}
