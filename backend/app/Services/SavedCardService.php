<?php

namespace App\Services;

use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Infrastructure\Interfaces\SavedCardGatewayInterface;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * A customer's tokenised saved cards, held by the payment gateway under a
 * gateway customer id stored on the user. Cards are saved by the gateway's
 * checkout (the app passes the customer id with `save: 1`); this service lists
 * and removes them. Card numbers never reach this server.
 *
 * Active only when `payments.saved_cards.enabled` is on and the bound gateway
 * implements {@see SavedCardGatewayInterface}.
 */
class SavedCardService
{
    public function enabled(): bool
    {
        return (bool) config('payments.saved_cards.enabled') && $this->gateway() !== null;
    }

    /**
     * The user's gateway customer id, created on first use. Null when saved
     * cards are disabled.
     */
    public function customerIdFor(User $user): ?string
    {
        $gateway = $this->enabled() ? $this->gateway() : null;

        if (! $gateway) {
            return null;
        }

        if ($user->payment_customer_id) {
            return $user->payment_customer_id;
        }

        $customerId = $gateway->ensureCustomer([
            'name' => $user->name,
            'email' => $user->email,
            'contact' => $user->phone,
        ]);

        $user->forceFill(['payment_customer_id' => $customerId])->save();

        return $customerId;
    }

    /**
     * Customer id for a checkout. A gateway failure never blocks the payment
     * itself: the checkout simply opens without saved cards.
     */
    public function customerIdForCheckout(User $user): ?string
    {
        try {
            return $this->customerIdFor($user);
        } catch (\Throwable $e) {
            Log::warning('Saved cards unavailable for checkout', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function cardsFor(User $user): array
    {
        $gateway = $this->enabled() ? $this->gateway() : null;

        if (! $gateway || ! $user->payment_customer_id) {
            return [];
        }

        return $gateway->listSavedCards($user->payment_customer_id);
    }

    /**
     * Remove one of the user's own saved cards. The token must be among the
     * user's cards, so a token id belonging to someone else is refused before
     * the gateway is called.
     *
     * @throws RuntimeException when the card is not one of the user's
     */
    public function delete(User $user, string $tokenId): void
    {
        $owned = collect($this->cardsFor($user))->contains(fn (array $card) => $card['id'] === $tokenId);

        if (! $owned) {
            throw new RuntimeException('Saved card not found');
        }

        $this->gateway()->deleteSavedCard((string) $user->payment_customer_id, $tokenId);
    }

    private function gateway(): ?SavedCardGatewayInterface
    {
        $gateway = app(PaymentGatewayInterface::class);

        return $gateway instanceof SavedCardGatewayInterface ? $gateway : null;
    }
}
