# Escrow public keys

The public keys that counters wrap their database keys to (ADR 0047 §7).
Each is `escrow-<id>.pub.pem` (`v1`, `v2`, …), an RSA-4096 public key in PEM
(SubjectPublicKeyInfo), with its fingerprint in `config/escrow.php`.

- **Public keys only.** A private key never comes into this repository, the
  server or a package. Nitin keeps it offline, with its backup
  (`docs/runbooks/counter-key-escrow.md`).
- The counter app carries the same public keys, compiled in. The server only
  names which one is current, and stores what the devices send.
- A key stays here, listed in `escrow.keys`, while any blob names it.
- `php artisan escrow:status` checks every listed key: an RSA-4096 public key,
  matching its fingerprint, with no private key in the file.
