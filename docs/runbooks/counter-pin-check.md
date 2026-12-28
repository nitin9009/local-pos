# Counter offline PIN check (A2-2, ADR 0023 §6)

When the server can't be reached, a cashier who signed in online on this counter within 7 days can still sign in with their PIN. The counter checks the PIN against a verifier it made at that online sign-in, with a key in the PC's key store that can't be exported (ADR 0023 amendment of 28 Dec 2026, "the offline check as built").

This runbook covers four things:

1. Which keyed function a PC's key store gave the PIN key, and how to check it.
2. How long Argon2id takes on a PC whose device key is only in software, and how to time it on the reference PC.
3. What to do when a cashier is locked offline.
4. What the log says about each sign-in.

Nothing here talks to the server or touches shop data.

## 1. Which keyed function a PC uses

The app tries HMAC-SHA256 first, then RSA-2048 with PKCS#1 v1.5 padding (never PSS). It makes the PIN key once the device is approved, in the same store as the device key, and writes one log line, with no secrets in it:

```
The PIN key was made {"store":"tpm","function":"rsa-pkcs1","hmac_refused":"0x80090029 The requested operation is not supported."}
```

The log is in `%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter\logs`.

| PC | Store | Function | Why not HMAC |
| --- | --- | --- | --- |
| Dev PC (28 Dec 2026) | TPM (Platform Crypto Provider) | `rsa-pkcs1` | `0x80090029 The requested operation is not supported.` |
| Dev PC (28 Dec 2026) | Software (Software Key Storage Provider) | `rsa-pkcs1` | `0x80090029 The requested operation is not supported.` |
| Reference PC | to come | | |

To check a PC without signing anyone in, run the app's own test on it. It makes a PIN key in each store, checks that the same PIN gives the same value twice and another PIN a different one, then deletes the keys:

```powershell
.\local_pos_counter-<hex>.exe --include-ignored --nocapture --test-threads 1 pin_key_answers_the_same_twice
```

Build the test program the way runbook `counter-timing.md` §1 says. The TPM test is marked ignored because a PC without a TPM 2.0 fails it; `--include-ignored` runs it with the software one. Each test prints the store, the function, and why HMAC was refused.

## 2. Argon2id's time on a software-key PC

On a PC whose device key is only in software, the check puts Argon2id under the keyed function, so trying every 6-digit PIN against a copied database takes days instead of under a second. The target is about 250 ms a check on the reference PC (Nitin, 28 Dec 2026).

The cost in this release is **64 MiB, 3 passes, 1 lane** (`check::ARGON`). Each check stores its own cost, so a later release can change it without wiping anyone's check.

To time it, run on the PC being measured, with other programs closed:

```powershell
.\local_pos_counter-<hex>.exe --ignored --nocapture --test-threads 1 argon_time_on_this_pc
```

It runs Argon2id 7 times and prints the fastest, median and slowest.

| PC | Cost | Fastest | Median | Slowest |
| --- | --- | --- | --- | --- |
| **Dev PC, not the reference PC** (28 Dec 2026, release build) | m=65536, t=3, p=1 | 261 ms | 279 ms | 299 ms |
| Reference PC | m=65536, t=3, p=1 | to come | | |

If the reference PC's median is well away from 250 ms, change the number of passes (`t`) in `counter/src-tauri/src/cashiers/check.rs`, in its own pull request, with the new figures here. Change the memory (`m`) only if the passes alone can't reach it: 64 MiB is what makes a graphics card's many cores little help to an attacker.

On a software-key PC, an online sign-in takes this long once more after the server's answer, to make the new verifier, and an offline sign-in takes it once, to check the PIN.

## 3. A cashier locked offline

Five wrong PINs in a row while the counter is offline lock that cashier offline. The counter then refuses every offline sign-in for them, without checking the PIN, and shows:

> Locked: too many wrong PINs. Connect the counter to the internet, or ask another cashier to sign in.

No time ends this lock, and restarting the app or the PC doesn't either (ADR 0023 amendment "the offline check as built"). Pulling the network cable forces the offline check, so this lock is the only brake on guessing a PIN offline. To clear it:

1. Connect the counter to the internet, so the server can be reached.
2. The cashier signs in. The server's own lockout decides: if it has the cashier locked, they wait as it says, or an Admin unlocks the PIN on the People page.
3. An online sign-in clears the offline lock.

Meanwhile another cashier can sign in, offline too. Ten failed offline sign-ins on the counter within 15 minutes, for any cashiers, pause PIN entry on that counter for 15 minutes. A restart doesn't end the pause.

## 4. What the log says about each sign-in

The log is in `%LOCALAPPDATA%\com.adaptiveenterprisesolutions.localpos.counter\logs`, one JSON object a line. It never holds a PIN, a session token, a verifier, or a name typed at the counter; a cashier is named by their membership ID only.

| Line | When | Fields |
| --- | --- | --- |
| `A cashier signed in online` | the server accepted the PIN | `membership_id` |
| `The server refused a PIN sign-in` | the server answered no | `membership_id`, `refused` (`wrong_pin`, `locked`, `paused`, `temporary_expired` or `device_refused`), `http_status` |
| `A PIN sign-in went to the offline check` | the server couldn't be used for this sign-in | `membership_id`, `reason` (`no_answer`, `timeout`, `server_error` with `http_status`, or `unreadable`) |
| `A cashier signed in offline` | the offline check matched | `membership_id` |
| `Offline PIN sign-in failed` | the offline check didn't match | `locked`, `paused` |

So the log shows, for each sign-in, whether it reached the server and why not. A run of wrong PINs that the server answered (`refused: wrong_pin`, then `locked`) means the counter was online, whatever the PC's Wi-Fi icon said.

The logger blanks any field whose name contains a word such as `pin` or `key`, whatever it holds (`src-tauri/src/log.rs`). Fields that carry nothing secret are named to pass it: the key's `store`, a pull's `checks_dropped`, and a wipe's `checks` and `lockouts`.
