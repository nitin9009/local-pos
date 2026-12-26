<?php

declare(strict_types=1);

/*
 * The offline key escrow (ADR 0047 §7): the public keys counters wrap their
 * database keys to. Nitin generates each key pair offline (runbook
 * counter-key-escrow.md); only the public key comes here, as
 * resources/escrow/escrow-<id>.pub.pem, with the SHA-256 fingerprint of its
 * DER form. The counter app carries the same public keys compiled in, so a
 * server can only name which one is current, never hand out another.
 *
 * A platform security setting, not a business setting and not in .env:
 * changing the current key is a pull request, released with the counter app
 * that carries it.
 */
return [
    // The key counters wrap to now, or null until the first key is here.
    // The pull names it; the device API refuses any other.
    'current' => null,

    // Every key a stored blob may name: id => fingerprint (lowercase hex of
    // SHA-256 over the DER SubjectPublicKeyInfo). Keys are never removed
    // while a blob names them.
    'keys' => [
    ],

    // Where the public keys are. Tests point it at their fixtures.
    'directory' => resource_path('escrow'),
];
