<?php

namespace App\Infrastructure\Interfaces;

/**
 * Optional capability of a payment gateway: tokenised saved cards held under
 * a gateway-side customer (RBI card-on-file tokenisation). Cards are saved by
 * the gateway's own checkout; the app only lists and removes the tokens.
 */
interface SavedCardGatewayInterface
{
    /**
     * Create (or return the existing) gateway customer for these details.
     *
     * @param  array{name: string|null, email: string|null, contact: string|null}  $customer
     * @return string the gateway customer id
     */
    public function ensureCustomer(array $customer): string;

    /**
     * The customer's saved card tokens, normalised.
     *
     * @return list<array{id: string, network: string|null, issuer: string|null, last4: string|null, type: string|null, expiry_month: int|null, expiry_year: int|null, created_at: int|null}>
     */
    public function listSavedCards(string $customerId): array;

    /**
     * Delete one token that belongs to this customer.
     */
    public function deleteSavedCard(string $customerId, string $tokenId): void;
}
