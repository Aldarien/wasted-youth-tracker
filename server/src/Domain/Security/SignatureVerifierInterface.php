<?php

namespace Zieren\WYT\Domain\Security;

interface SignatureVerifierInterface
{
    /**
     * Steps 2 and 4 of docs/api/v1.md section 3.3: timestamp within the 300 second window,
     * then the Ed25519 signature over the canonical string. Device lookup (step 3) and the
     * nonce replay check (step 5) are the caller's concern.
     *
     * @param string $publicKey raw 32-byte Ed25519 public key
     * @throws SignatureException timestamp_out_of_window or bad_signature
     */
    public function verify(SignedRequest $request, string $publicKey): void;
}
