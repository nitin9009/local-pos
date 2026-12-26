# The counter key escrow (ADR 0047 §7)

Each counter's database is encrypted with its own key, which the PC's TPM (or DPAPI) protects. If a PC dies with bills not yet pushed, the escrow is how those bills can still be recovered. The counter also encrypts its database key to the **escrow public key** and sends that "blob" to the server. Only the **escrow private key** can open a blob. Nitin keeps that key offline, and it never reaches the host, GitHub, chat, email or a cloud drive.

| What | Where |
| --- | --- |
| The private key, encrypted under its passphrase with scrypt | Two plain USB drives from a known brand, kept in different places |
| The passphrase | A password manager, plus a sealed paper copy kept apart from the drives |
| The public key | `server/resources/escrow/escrow-<id>.pub.pem`, compiled into the counter app too |
| Its fingerprint | `server/config/escrow.php` and the log at the end of this runbook |
| The blobs | The server's `device_key_escrows` table, insert-only |

Key IDs are `v1`, `v2`, … in order.

## 1. Generate a key (once, and at each rotation)

### Before you start

- **Two new plain USB drives** from a known brand, bought from a shop you trust. They aren't encrypted: Windows 11 Home has no BitLocker To Go, and VeraCrypt isn't used (Nitin, 26 Dec 2026). The key file's own passphrase protects the key (see below).
- **The passphrase**, made by your password manager: at least 6 random words, or at least 24 random characters. Save it in the password manager before you begin. The paper copy comes at the end (step 14).
- **The PC**: Windows with Git for Windows. In Settings → System → Clipboard, turn **Clipboard history** off, so the passphrase you paste isn't kept.
- Then take the PC **offline**: unplug the network cable and turn Wi-Fi off. It stays offline until step 15.

### How the key is protected

The private key file is encrypted with AES-256 under a key that **scrypt** works out from the passphrase (N = 16384, r = 8, p = 32).

- scrypt is slow on purpose: each try of a passphrase takes about 2 seconds on Nitin's PC and needs 16 MiB of memory. That memory makes guessing on graphics cards far costlier than with PBKDF2, which needs almost none.
- Git for Windows' OpenSSL refuses scrypt settings above 32 MiB, both when it writes a key and when it reads one. So N can't go higher, and p = 32 adds the work instead: about six times OWASP's minimum for scrypt. **Never raise N**: OpenSSL refuses it here, and a key written elsewhere with more memory couldn't be read back here.
- The key is encrypted by the same command that makes it (step 6). The unencrypted key passes only through memory, and the only file ever written is the encrypted one, on the USB drive. It never touches `C:`.

### Steps

Work in **Windows PowerShell** (Start, then "Windows PowerShell"). Not PowerShell ISE, and not Git Bash: these are PowerShell commands.

- Run **one command at a time**: paste it, press Enter, and check its result against this page before the next.
- Plug in only the first drive for now.
- The commands use `v1`. At a rotation, use the new key ID throughout.

1. Point at Git for Windows' own OpenSSL, and check it:

   ```powershell
   $openssl = "C:\Program Files\Git\mingw64\bin\openssl.exe"
   ```

   ```powershell
   & $openssl version
   ```

   It prints `OpenSSL 3.` and the rest of its version (3.5.4 when this was written).

2. Find the first drive's letter:

   ```powershell
   Get-Volume | Where-Object DriveType -eq Removable | Format-Table DriveLetter, FileSystemLabel, Size
   ```

   It lists the drive. If it lists nothing, find the drive's letter in File Explorer. Put the letter in the next command (`E:` here):

   ```powershell
   $drive = "E:"
   ```

3. Make a folder on the drive, and go into it:

   ```powershell
   New-Item -ItemType Directory -Force "$drive\escrow"
   ```

   ```powershell
   Set-Location "$drive\escrow"
   ```

   ```powershell
   (Get-Location).Path
   ```

   It must print `E:\escrow`, with your drive's letter. If it shows anything on `C:`, stop. Nothing has been written yet; start again at step 2.

4. Paste the passphrase from the password manager, twice. Nothing shows as you paste; press Enter each time:

   ```powershell
   $first = Read-Host 'Passphrase' -AsSecureString
   ```

   ```powershell
   $again = Read-Host 'Passphrase again' -AsSecureString
   ```

5. Check the two copies, then hand the passphrase to OpenSSL for this window only:

   ```powershell
   if ([Net.NetworkCredential]::new('', $first).Password -cne [Net.NetworkCredential]::new('', $again).Password) { 'They differ: start again at step 4.' } elseif ($first.Length -lt 24) { 'Shorter than 24 characters: make a longer one, and start again at step 4.' } else { 'They match.' }
   ```

   Carry on only after `They match.`

   ```powershell
   $env:ESCROW_PASS = [Net.NetworkCredential]::new('', $first).Password
   ```

   The passphrase now lives only in this window's memory, besides the password manager:
   - `Read-Host` keeps what you paste out of the command history.
   - OpenSSL reads it from the window (`env:ESCROW_PASS`), so it never appears in a command.
   - Step 13 removes it.

6. Generate the key and encrypt it, in one command. It takes a few seconds, and the dots and pluses it prints are normal:

   ```powershell
   & $openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 | & $openssl pkcs8 -topk8 -v2 aes-256-cbc -scrypt -scrypt_N 16384 -scrypt_r 8 -scrypt_p 32 -passout env:ESCROW_PASS -out escrow-v1.key.pem
   ```

   ```powershell
   Get-Content escrow-v1.key.pem -TotalCount 1
   ```

   It must print `-----BEGIN ENCRYPTED PRIVATE KEY-----`. If it prints anything else, stop, and don't use that drive for the key.

7. Check how the key is protected:

   ```powershell
   & $openssl asn1parse -in escrow-v1.key.pem | Select-String 'OBJECT|INTEGER' | ForEach-Object Line
   ```

   It prints six lines, ending in `:PBES2`, `:scrypt`, `:4000`, `:08`, `:20` and `:aes-256-cbc`. The numbers are N = 16384, r = 8 and p = 32, in hexadecimal.

8. Write the public key, check its size, and work out its fingerprint (the SHA-256 of its DER form):

   ```powershell
   & $openssl pkey -in escrow-v1.key.pem -passin env:ESCROW_PASS -pubout -out escrow-v1.pub.pem
   ```

   ```powershell
   & $openssl pkey -pubin -in escrow-v1.pub.pem -noout -text | Select-Object -First 1
   ```

   That prints `Public-Key: (4096 bit)`.

   ```powershell
   & $openssl pkey -pubin -in escrow-v1.pub.pem -outform DER -out escrow-v1.pub.der
   ```

   ```powershell
   (Get-FileHash -Algorithm SHA256 escrow-v1.pub.der).Hash.ToLower()
   ```

   That prints 64 hex characters: the fingerprint. Note it with the date, for the log (§6). It isn't a secret.

9. Check that the pair works, as a counter will use it: §3's steps 2 to 6, here. The passphrase is already in place.

10. Plug in the second drive, find its letter as in step 2, and copy the folder to it (`F:` here):

    ```powershell
    $drive2 = "F:"
    ```

    ```powershell
    New-Item -ItemType Directory -Force "$drive2\escrow"
    ```

    ```powershell
    Copy-Item "$drive\escrow\escrow-v1.*" "$drive2\escrow\"
    ```

    ```powershell
    Set-Location "$drive2\escrow"
    ```

    ```powershell
    (Get-FileHash "$drive\escrow\escrow-v1.key.pem").Hash -eq (Get-FileHash escrow-v1.key.pem).Hash
    ```

    That prints `True`: the copy is exact.

11. Check the second drive's copy: §3's steps 2 to 6 again, here.

12. Copy **only** the public key into the repository on this PC, for the key's pull request. Never copy `escrow-v1.key.pem` anywhere but the two drives:

    ```powershell
    Copy-Item escrow-v1.pub.pem D:\php\htdocs\project\local-pos\server\resources\escrow\
    ```

13. Forget the passphrase, and step off the drives:

    ```powershell
    Remove-Item Env:ESCROW_PASS
    ```

    ```powershell
    Remove-Variable first, again
    ```

    ```powershell
    Set-Location $HOME
    ```

    Then close the PowerShell window.

14. Eject both drives (Safely Remove Hardware). In Settings → System → Clipboard, press **Clear**. Write the passphrase on paper, seal it in an envelope, and keep it apart from both drives. Take the drives to their two places.

15. Only now put the PC back online.

### Putting the public key in place

1. `escrow-v1.pub.pem` is in `server/resources/escrow/` (step 12).
2. Send the fingerprint in chat. A fingerprint and a public key are not secrets.
3. A pull request adds the key to `config/escrow.php` (`'keys' => ['v1' => '<fingerprint>']`) and makes it current (`'current' => 'v1'`).
4. CI checks that the file is an RSA-4096 public key, that it matches the fingerprint, and that it holds no private key (`EscrowKeysTest`).
5. The counter app carries the same file, compiled in, from A3-1. A server can then only say which key is current: it can never hand a counter another key.

After deploy, check in cPanel Terminal:

```bash
cd ~/apps/local-pos/current
/usr/local/bin/php artisan escrow:status
```

It prints `Current escrow key: v1, fingerprint …`, which should be the fingerprint you recorded. Then it lists each business's active devices, with whether the server holds a blob for them on the current key. It never prints a blob. Any problem with a key is printed in red, and the command fails.

## 2. Keep it safe

- The drives are plain, so anyone who holds one has the encrypted key. Its passphrase and scrypt are what protect it. That is why the passphrase is long and random, and never reused.
- Keep the two drives in different places, for example one at home and one at the office or in a bank locker. Label them plainly ("Escrow 1", "Escrow 2"), with nothing on them but the `escrow` folder.
- Keep the paper passphrase sealed, and away from both drives.
- Never put the private key on the host, in GitHub (not even as a secret), in chat, in email, on a cloud drive or on a PC's own disk. Never type its passphrase on a PC that is online.
- USB drives fade over the years. The twice-yearly check (§3) catches a failing one; replace it by copying from the other drive (§1, steps 10 and 11).

## 3. Check twice a year, and after each rotation

Do this from each drive in turn, offline, in Windows PowerShell, one command at a time. It wraps 32 random bytes with the public key, the same way a counter does (RSA-OAEP with SHA-256 and a label), and unwraps them with the private key and the passphrase.

1. Unless you've come here from §1 (where all this is already done): take the PC offline, plug in one drive, and set up:

   ```powershell
   $openssl = "C:\Program Files\Git\mingw64\bin\openssl.exe"
   ```

   ```powershell
   Set-Location E:\escrow
   ```

   ```powershell
   $first = Read-Host 'Passphrase' -AsSecureString
   ```

   ```powershell
   $env:ESCROW_PASS = [Net.NetworkCredential]::new('', $first).Password
   ```

2. Make the label and 32 random bytes:

   ```powershell
   $label = "com.adaptiveenterprisesolutions.localpos.counter.db-key.v1:check"
   ```

   ```powershell
   $hex = -join ([Text.Encoding]::ASCII.GetBytes($label) | ForEach-Object { $_.ToString("x2") })
   ```

   ```powershell
   & $openssl rand -out check-key.bin 32
   ```

3. Wrap them with the public key:

   ```powershell
   & $openssl pkeyutl -encrypt -pubin -inkey escrow-v1.pub.pem -in check-key.bin -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 -pkeyopt rsa_mgf1_md:sha256 -pkeyopt "rsa_oaep_label:$hex" -out check.blob
   ```

4. Unwrap them with the private key. This takes about 2 seconds (scrypt):

   ```powershell
   & $openssl pkeyutl -decrypt -inkey escrow-v1.key.pem -passin env:ESCROW_PASS -in check.blob -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha256 -pkeyopt rsa_mgf1_md:sha256 -pkeyopt "rsa_oaep_label:$hex" -out check-out.bin
   ```

5. Compare:

   ```powershell
   (Get-FileHash check-key.bin).Hash -eq (Get-FileHash check-out.bin).Hash
   ```

6. Tidy up:

   ```powershell
   Remove-Item check-key.bin, check.blob, check-out.bin
   ```

7. If you set the passphrase in step 1, forget it, then close the window and eject the drive:

   ```powershell
   Remove-Item Env:ESCROW_PASS
   ```

   ```powershell
   Remove-Variable first
   ```

What the result means:

- `True` in step 5 means the drive's key and your passphrase both work. Record the date in the log.
- If step 4 prints errors ending in `maybe wrong password` and `pkeyutl: Error loading key`, the passphrase was most likely pasted wrongly. Skip step 5, tidy up (step 6: a complaint that `check-out.bin` doesn't exist is expected then), and start again at step 1.
- If that happens again with the passphrase pasted carefully, or step 5 prints `False`, that drive's copy is not usable. Copy the folder over from the drive that works (§1, steps 10 and 11), check again, and record what happened.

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
