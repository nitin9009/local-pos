# The counter key escrow (ADR 0047 §7)

Each counter's database is encrypted with its own key, which the PC's TPM (or DPAPI) protects. If a PC dies with bills not yet pushed, the escrow is how those bills can still be recovered. The counter also encrypts its database key to the **escrow public key** and sends that "blob" to the server. Only the **escrow private key** can open a blob. Nitin keeps that key offline, and it never reaches the host, GitHub, chat, email or a cloud drive.

| What | Where |
| --- | --- |
| The private key, encrypted with a passphrase | Two encrypted USB drives, kept in different places |
| The passphrase | A password manager, plus a sealed paper copy kept apart from the drives |
| The public key | `server/resources/escrow/escrow-<id>.pub.pem`, compiled into the counter app too |
| Its fingerprint | `server/config/escrow.php` and the log at the end of this runbook |
| The blobs | The server's `device_key_escrows` table, insert-only |

Key IDs are `v1`, `v2`, … in order.

## 1. Generate a key (once, and at each rotation)

You need:

- a Windows PC with Git for Windows, **offline** while you work: unplug the cable and turn Wi-Fi off;
- the two USB drives, each encrypted with BitLocker To Go;
- a new passphrase from your password manager: at least 6 random words, or 20 random characters.

Work in **Windows PowerShell** (not PowerShell ISE, not Git Bash: mintty can't read a passphrase prompt). Commands use Git for Windows' own OpenSSL by its full path. Swap in your drive letter and key ID (`E:` and `v1` here).

1. Make a folder on the first drive. The private key is written straight to the drive and never touches the PC's disk:

   ```powershell
   $openssl = "C:\Program Files\Git\mingw64\bin\openssl.exe"
   & $openssl version
   New-Item -ItemType Directory -Force E:\escrow
   Set-Location E:\escrow
   ```

   `version` should print OpenSSL 3.x.

2. Generate the key. OpenSSL asks for the passphrase twice; paste it from the password manager:

   ```powershell
   & $openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -aes-256-cbc -out escrow-v1.key.pem
   ```

3. Write the public key, and its fingerprint (the SHA-256 of its DER form). OpenSSL asks for the passphrase once more:

   ```powershell
   & $openssl pkey -in escrow-v1.key.pem -pubout -out escrow-v1.pub.pem
   & $openssl pkey -pubin -in escrow-v1.pub.pem -outform DER -out escrow-v1.pub.der
   (Get-FileHash -Algorithm SHA256 escrow-v1.pub.der).Hash.ToLower()
   ```

   The last line prints 64 hex characters, the fingerprint. Write it in the log (§6) with the date.

4. Check that the pair works, as a counter will use it (§3, "the check").
5. Copy the folder to the second drive. Then check that drive too (§3).
6. Copy **only** `escrow-v1.pub.pem` to a separate plain USB stick, to take it to the work PC. Never copy `escrow-v1.key.pem` anywhere but the two encrypted drives.
7. Eject both encrypted drives before the PC goes back online.

### Putting the public key in place

1. Copy `escrow-v1.pub.pem` into `server/resources/escrow/` on the work PC.
2. Send the fingerprint in chat. A fingerprint and a public key are not secrets.
3. A pull request adds the key to `config/escrow.php` (`'keys' => ['v1' => '<fingerprint>']`) and makes it current (`'current' => 'v1'`). For `v1`, that is the escrow server PR itself, or the one after it.
4. CI checks that the file is an RSA-4096 public key, that it matches the fingerprint, and that it holds no private key (`EscrowKeysTest`).
5. The counter app carries the same file, compiled in, from A3-1. A server can then only say which key is current: it can never hand a counter another key.

After deploy, check in cPanel Terminal:

```bash
cd ~/apps/local-pos/current
/usr/local/bin/php artisan escrow:status
```

It prints `Current escrow key: v1, fingerprint …`, which should be the fingerprint you recorded. Then it lists each business's active devices, with whether the server holds a blob for them on the current key. It never prints a blob. Any problem with a key is printed in red, and the command fails.

## 2. Keep it safe

- Keep the two drives in different places, for example one at home and one at the office or in a bank locker.
- Keep the paper passphrase sealed, and away from both drives.
- Never put the private key on the host, in GitHub (not even as a secret), in chat, in email or on a cloud drive. Never type its passphrase on a PC that is online.

## 3. Check twice a year, and after each rotation

Do this from each drive in turn, offline, in PowerShell. It wraps 32 random bytes with the public key (the same RSA-OAEP with SHA-256 and a label that a counter uses) and unwraps them with the private key:

```powershell
$openssl = "C:\Program Files\Git\mingw64\bin\openssl.exe"
Set-Location E:\escrow
$label = "com.adaptiveenterprisesolutions.localpos.counter.db-key.v1:check"
$hex = -join ([Text.Encoding]::ASCII.GetBytes($label) | ForEach-Object { $_.ToString("x2") })
& $openssl rand -out check-key.bin 32
& $openssl pkeyutl -encrypt -pubin -inkey escrow-v1.pub.pem -in check-key.bin -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 -pkeyopt rsa_mgf1_md:sha256 -pkeyopt "rsa_oaep_label:$hex" -out check.blob
& $openssl pkeyutl -decrypt -inkey escrow-v1.key.pem -in check.blob -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 -pkeyopt rsa_mgf1_md:sha256 -pkeyopt "rsa_oaep_label:$hex" -out check-out.bin
(Get-FileHash check-key.bin).Hash -eq (Get-FileHash check-out.bin).Hash
Remove-Item check-key.bin, check.blob, check-out.bin
```

- `True` on the second-to-last line means the drive's key and your passphrase both work. Record the date in the log.
- `False`, or a passphrase error, means that drive's copy is not usable. Copy the folder over from the drive that works, check again, and record what happened.

## 4. Rotate

Rotate when a drive or the passphrase may have been exposed, when someone who knew the passphrase leaves, and otherwise every two years:

1. Generate `escrow-v2` (§1, with `v2` throughout) and check it (§3).
2. A counter app release adds `escrow-v2.pub.pem` beside v1. The server lists v2 in `escrow.keys`, still with v1 current.
3. When every active counter runs that release, a PR makes v2 current. Each counter's next pull names v2, and the counter sends a new blob for it. The server adds a row and keeps the v1 row.
4. When `escrow:status` shows every active device held on v2 (revoked devices don't count), destroy every copy of `escrow-v1.key.pem`, on both drives, and record it. Keep v1 listed in `escrow.keys` while any blob names it.

If v1 may be compromised, also revoke and hand over any device that can't wrap again (ADR 0037).

## 5. Restore (not yet available)

Restoring a dead counter's bills needs three things that come in one pull request before A9:

- an owner's or Admin's approval of the recovery in the back office;
- the export command;
- the counter's recovery mode.

The outline is in ADR 0047 §7. Until then, a blob can't be exported, and no restore is possible.

## 6. Log

| Date | Key | What | Who | Fingerprint / notes |
| --- | --- | --- | --- | --- |
| | v1 | Generated | Nitin | |
