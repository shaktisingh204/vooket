<?php

namespace App\Http\Controllers\API;

use App\Services\SavedCardService;
use Illuminate\Http\Request;

class SavedCardController extends BaseController
{
    public function __construct(private SavedCardService $savedCards) {}

    /**
     * GET /api/v1/payments/saved-cards
     *
     * `enabled = false` tells the app to hide the saved-cards section.
     */
    public function index(Request $request)
    {
        if (! $this->savedCards->enabled()) {
            return $this->success(['enabled' => false, 'cards' => []]);
        }

        try {
            return $this->success(['enabled' => true, 'cards' => $this->savedCards->cardsFor($request->user())]);
        } catch (\Throwable $e) {
            return $this->error('Saved cards are unavailable right now. Please try again.', null, 503);
        }
    }

    /**
     * DELETE /api/v1/payments/saved-cards/{token}
     */
    public function destroy(Request $request, string $token)
    {
        if (! $this->savedCards->enabled()) {
            return $this->error('Saved cards are not enabled', null, 404);
        }

        try {
            $this->savedCards->delete($request->user(), $token);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), null, 404);
        } catch (\Throwable $e) {
            return $this->error('Could not remove the card. Please try again.', null, 503);
        }

        return $this->success(null, 'Card removed');
    }
}
