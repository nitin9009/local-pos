# C0: crates and npm packages for A1

Status: **approved for A1 as listed (Nitin, 25 Dec 2026), on two conditions** (ADR 0046 §9):

1. A1 adds a CI check for licences and advisories (cargo-deny or similar, asked for before it is added), with a policy that refuses GPL and AGPL and flags MPL. **Done in A1a:** cargo-deny 0.22.3, approved 25 Dec 2026 (§7).
2. Each item listed for A1 in §4 and §5 is asked for when A1 reaches it: the licence-notice tool, `@tauri-apps/cli`, the updater plugin, and Perl on CI for OpenSSL.

Every version is pinned exactly (`=` in `Cargo.toml`, an exact version in `package.json`), and both lock files are committed: `spikes/c0-tauri/src-tauri/Cargo.lock` and `spikes/c0-tauri/package-lock.json`.

Nothing was installed globally. There was no `npm -g` and no `cargo install`. The crates were downloaded into the D: cargo home's registry cache (`D:\Software\rust\cargo\registry`), and the one npm package into `spikes/c0-tauri/node_modules`. The repository root's `package-lock.json` is unchanged.

## 1. Crates the spike names (direct)

| Crate | Version | Licence | What it is for |
| --- | --- | --- | --- |
| tauri | 2.13.1 | Apache-2.0 OR MIT | The app shell: the WebView2 window, commands (the bridge to the UI) and capabilities. The latest stable release; 3.0 is still alpha. |
| tauri-build | 2.8.1 | Apache-2.0 OR MIT | Build time only: embeds the built UI, the icon and the Windows manifest. |
| serde | 1.0.230 | MIT OR Apache-2.0 | Data to and from the UI (commands' arguments and answers). |
| serde_json | 1.0.157 | MIT OR Apache-2.0 | JSON for the above, and for the spike's results. |
| rusqlite | 0.44.0 | MIT | SQLite from Rust. Feature `bundled-sqlcipher-vendored-openssl`: it compiles SQLCipher and OpenSSL from source, so nothing is taken from the PC. |
| windows | 0.61.3 | MIT OR Apache-2.0 | Microsoft's Win32 bindings: the spooler (`OpenPrinterW`, `WritePrinter`), CNG (`NCrypt*`, the TPM's Platform Crypto Provider), DPAPI, `BCryptGenRandom`. The same version Tauri uses, so it isn't compiled twice. |
| qrcode | 0.15.0 | MIT OR Apache-2.0 | The UPI payment QR on screen, offline (ADR 0035 §12; the phase plan asks C0 to name one). SVG output only, with no image crates. The printed receipt uses the printer's own QR command (`GS ( k`) and needs no crate. |

## 2. What the bundled C sources are

These come inside crates. They don't appear as separate crates, but their licences apply to what we ship.

| Source | Version (from the build) | Licence | Comes in |
| --- | --- | --- | --- |
| SQLCipher Community Edition (Zetetic) | 4.21.0 community (`PRAGMA cipher_version`) | BSD-3-Clause style: keep the copyright notice in the documentation or about box | `sqlcipher-src` 421.0.0+sqlcipher-4.21.0-sqlite-3.54.1-libtomcrypt-1.18.2, through `libsqlite3-sys` 0.41.0 (MIT) |
| SQLite | 3.54.1 | Public domain (the "blessing") | the same |
| OpenSSL (SQLCipher's crypto provider: `PRAGMA cipher_provider` = openssl) | OpenSSL 4.1.0, 23 Oct 2026 | Apache-2.0 | `openssl-src` 400.1.0+4.1.0 (MIT/Apache-2.0) |

`sqlcipher-src` also carries libtomcrypt (public domain / WTFPL) as an alternative crypto provider. This build doesn't use it: the provider reported is OpenSSL.

## 3. Licences to note across the whole tree

A Windows build compiles **242 crates**. 68 of them are used at build time only (build scripts, procedural macros and their dependencies). All the licences are permissive except the first row below, and nothing is GPL or LGPL.

| Licence | Crates | What it asks of us |
| --- | --- | --- |
| MPL-2.0 | cssparser, cssparser-macros, dtoa-short, selectors, option-ext (Tauri's HTML and CSS handling, and `dirs`) | File-level copyleft: only if we change those files must we publish our changes to them. Used unchanged, it is a notice in the third-party licences. |
| Unicode-3.0 | 18 ICU4X crates (through `url` and `idna`) | A notice. |
| BSD-3-Clause | alloc-no-stdlib, alloc-stdlib, brotli (with MIT), brotli-decompressor | A notice; no endorsement. |
| Zlib | foldhash, zlib-rs | Permissive; mark altered versions. |
| Apache-2.0 alone | tao (Tauri's windowing) | Permissive; keep NOTICE files. |

**Before A1 ships an installer:** it needs a third-party licences file covering the crates, SQLCipher's and OpenSSL's notices, and the npm packages in the built UI. Producing it needs a tool, such as `cargo-about` (MIT OR Apache-2.0). That is a new tool, so it will be asked for in A1.

## 4. npm packages

| Package | Version | Licence | Where |
| --- | --- | --- | --- |
| @tauri-apps/api | 2.13.0 | Apache-2.0 OR MIT | **New.** The spike's only npm package: `invoke()` for the Rust commands. No dependencies. Its version matches the `tauri` crate's. |

Taken from the repository root's `node_modules` (already approved, nothing added): react and react-dom 19.3.1 (MIT), vite 8.4.0 (MIT), @vitejs/plugin-react 6.3.0 (MIT), tailwindcss and @tailwindcss/vite 4.3.5 (MIT), typescript 5.9.3 (Apache-2.0), vitest 4.1.12 (MIT).

**Needed in A1, and not tried in C0:**

- `@tauri-apps/cli` 2.13.1 (Apache-2.0 OR MIT), to build the installer.
  - Its bundler downloads NSIS or WiX from GitHub on first use, which conflicts with our offline-build rule. A1 would need those tools provided another way (on the CI runner, from their official sources), and that is to be asked for.
  - C0 built with `cargo build` alone and made no installer.
- The Tauri updater plugin (`tauri-plugin-updater`) for signed updates (TDR-6, R13).
- Whatever printing and sync need beyond `windows`, asked for when A1 or A2 reaches it.

## 5. Tools used to build (installed earlier for C0, each asked for)

- Rust 1.101.0 stable (x86_64-pc-windows-msvc) at `D:\Software\rust`.
- Visual Studio 2026 Build Tools 18.13.2: MSVC 14.52.37025 and the Windows 11 SDK 10.0.28000.0.
- **XAMPP's Perl 5.32.1**, already on the PC at `D:\php\perl\bin`. `openssl-src` needs a native Windows Perl to configure OpenSSL. It was put on the PATH of the cargo process only, never on the user's or the machine's PATH. A1's CI runner will need a Perl too (Strawberry Perl is the usual choice), to be asked for then.
- No NASM, so OpenSSL is built without assembly. That is slower than the assembly build, but SQLCipher's cost is per page, and the lookups below are fast anyway.

## 6. Every crate in a Windows build

Generated from `cargo metadata --filter-platform x86_64-pc-windows-msvc` over the committed `Cargo.lock`. "Build time" means the crate never ships inside the exe.

Total: 242 crates (68 at build time only: build scripts, proc macros and their dependencies).

By licence expression:

- MIT OR Apache-2.0: 124
- MIT: 41
- Apache-2.0 OR MIT: 24
- Unicode-3.0: 18
- MIT/Apache-2.0: 7
- MPL-2.0: 5
- Unlicense OR MIT: 4
- BSD-3-Clause: 2
- Zlib: 2
- MIT OR Zlib OR Apache-2.0: 2
- MIT OR Apache-2.0 OR Zlib: 2
- Unlicense/MIT: 2
- 0BSD OR MIT OR Apache-2.0: 1
- BSD-3-Clause AND MIT: 1
- BSD-3-Clause/MIT: 1
- Apache-2.0 AND MIT: 1
- CC0-1.0 OR MIT-0 OR Apache-2.0: 1
- Apache-2.0 / MIT: 1
- MIT AND BSD-3-Clause AND blessing AND WTFPL: 1
- Apache-2.0: 1
- (MIT OR Apache-2.0) AND Unicode-3.0: 1

| Crate | Version | Licence | Used | Direct |
| --- | --- | --- | --- | --- |
| adler2 | 2.0.1 | 0BSD OR MIT OR Apache-2.0 | build time |  |
| aho-corasick | 1.1.5 | Unlicense OR MIT | in the app |  |
| alloc-no-stdlib | 3.0.0 | BSD-3-Clause | in the app |  |
| alloc-stdlib | 0.3.0 | BSD-3-Clause | in the app |  |
| anyhow | 1.0.105 | MIT OR Apache-2.0 | in the app |  |
| base64 | 0.23.1 | MIT OR Apache-2.0 | in the app |  |
| bit-set | 0.11.1 | Apache-2.0 OR MIT | in the app |  |
| bit-vec | 0.10.2 | Apache-2.0 OR MIT | in the app |  |
| bitflags | 2.13.2 | MIT OR Apache-2.0 | in the app |  |
| block-buffer | 0.12.3 | MIT OR Apache-2.0 | build time |  |
| brotli | 9.1.6 | BSD-3-Clause AND MIT | in the app |  |
| brotli-decompressor | 6.4.2 | BSD-3-Clause/MIT | in the app |  |
| byteorder | 1.5.1 | Unlicense OR MIT | build time |  |
| bytes | 1.12.2 | MIT | in the app |  |
| camino | 1.2.6 | MIT OR Apache-2.0 | in the app |  |
| cargo_metadata | 0.23.1 | MIT | in the app |  |
| cargo_toml | 1.0.1 | Apache-2.0 OR MIT | build time |  |
| cargo-platform | 0.3.5 | MIT OR Apache-2.0 | in the app |  |
| cc | 1.15.0 | MIT OR Apache-2.0 | build time |  |
| cfb | 0.14.0 | MIT | in the app |  |
| cfg-if | 1.0.5 | MIT OR Apache-2.0 | in the app |  |
| const-oid | 0.10.3 | Apache-2.0 OR MIT | build time |  |
| cookie | 0.18.4 | MIT OR Apache-2.0 | in the app |  |
| cpufeatures | 0.3.2 | MIT OR Apache-2.0 | build time |  |
| crc32fast | 1.5.6 | MIT OR Apache-2.0 | build time |  |
| crossbeam-channel | 0.5.17 | MIT OR Apache-2.0 | in the app |  |
| crossbeam-utils | 0.8.23 | MIT OR Apache-2.0 | in the app |  |
| crypto-common | 0.2.2 | MIT OR Apache-2.0 | build time |  |
| cssparser | 0.38.0 | MPL-2.0 | in the app |  |
| cssparser-macros | 0.7.1 | MPL-2.0 | build time |  |
| ctor | 1.0.15 | Apache-2.0 OR MIT | in the app |  |
| darling | 0.24.1 | MIT | build time |  |
| darling_core | 0.24.1 | MIT | build time |  |
| darling_macro | 0.24.1 | MIT | build time |  |
| deranged | 0.5.9 | MIT OR Apache-2.0 | in the app |  |
| derive_more | 2.1.1 | MIT | in the app |  |
| derive_more-impl | 2.1.1 | MIT | build time |  |
| digest | 0.11.3 | MIT OR Apache-2.0 | build time |  |
| dirs | 7.0.0 | MIT OR Apache-2.0 | in the app |  |
| dirs-sys | 0.5.0 | MIT OR Apache-2.0 | in the app |  |
| displaydoc | 0.2.7 | MIT OR Apache-2.0 | build time |  |
| dom_query | 0.30.1 | MIT | in the app |  |
| dpi | 0.1.2 | Apache-2.0 AND MIT | in the app |  |
| dtoa | 1.0.11 | MIT OR Apache-2.0 | in the app |  |
| dtoa-short | 0.3.5 | MPL-2.0 | in the app |  |
| dunce | 1.0.5 | CC0-1.0 OR MIT-0 OR Apache-2.0 | in the app |  |
| dyn-clone | 1.0.20 | MIT OR Apache-2.0 | in the app |  |
| embed-resource | 3.0.12 | MIT | build time |  |
| equivalent | 1.0.3 | Apache-2.0 OR MIT | in the app |  |
| erased-serde | 0.4.12 | MIT OR Apache-2.0 | in the app |  |
| fallible-iterator | 0.3.0 | MIT/Apache-2.0 | in the app |  |
| fallible-streaming-iterator | 0.1.9 | MIT/Apache-2.0 | in the app |  |
| fastrand | 2.5.0 | Apache-2.0 OR MIT | build time |  |
| fdeflate | 0.3.7 | MIT OR Apache-2.0 | build time |  |
| find-msvc-tools | 0.1.18 | MIT OR Apache-2.0 | build time |  |
| flate2 | 1.1.11 | MIT OR Apache-2.0 | build time |  |
| fnv | 1.0.7 | Apache-2.0 / MIT | in the app |  |
| foldhash | 0.2.0 | Zlib | in the app |  |
| form_urlencoded | 1.2.3 | MIT OR Apache-2.0 | in the app |  |
| getrandom | 0.3.4 | MIT OR Apache-2.0 | in the app |  |
| getrandom | 0.4.4 | MIT OR Apache-2.0 | in the app |  |
| glob | 0.3.4 | MIT OR Apache-2.0 | in the app |  |
| hashbrown | 0.17.2 | MIT OR Apache-2.0 | in the app |  |
| hashlink | 0.12.3 | MIT OR Apache-2.0 | in the app |  |
| heck | 0.5.0 | MIT OR Apache-2.0 | in the app |  |
| html5ever | 0.40.1 | MIT OR Apache-2.0 | in the app |  |
| http | 1.6.0 | MIT OR Apache-2.0 | in the app |  |
| hybrid-array | 0.4.16 | MIT OR Apache-2.0 | build time |  |
| ico | 0.6.0 | MIT | build time |  |
| icu_collections | 2.4.0 | Unicode-3.0 | in the app |  |
| icu_locale_core | 2.4.0 | Unicode-3.0 | in the app |  |
| icu_normalizer | 2.4.0 | Unicode-3.0 | in the app |  |
| icu_normalizer_data | 2.4.0 | Unicode-3.0 | in the app |  |
| icu_properties | 2.4.0 | Unicode-3.0 | in the app |  |
| icu_properties_data | 2.4.0 | Unicode-3.0 | in the app |  |
| icu_provider | 2.4.0 | Unicode-3.0 | in the app |  |
| ident_case | 1.0.1 | MIT/Apache-2.0 | build time |  |
| idna | 1.1.0 | MIT OR Apache-2.0 | in the app |  |
| idna_adapter | 1.2.2 | Apache-2.0 OR MIT | in the app |  |
| indexmap | 2.15.0 | Apache-2.0 OR MIT | in the app |  |
| infer | 0.22.0 | MIT | in the app |  |
| itoa | 1.0.19 | MIT OR Apache-2.0 | in the app |  |
| json-patch | 5.0.0 | MIT/Apache-2.0 | in the app |  |
| jsonptr | 0.8.2 | MIT OR Apache-2.0 | in the app |  |
| keyboard-types | 0.8.3 | MIT OR Apache-2.0 | in the app |  |
| libc | 0.2.192 | MIT OR Apache-2.0 | in the app |  |
| libsqlite3-sys | 0.41.0 | MIT | in the app |  |
| litemap | 0.8.3 | Unicode-3.0 | in the app |  |
| lock_api | 0.4.14 | MIT OR Apache-2.0 | in the app |  |
| log | 0.4.35 | MIT OR Apache-2.0 | in the app |  |
| markup5ever | 0.40.0 | MIT OR Apache-2.0 | in the app |  |
| memchr | 2.8.4 | Unlicense OR MIT | in the app |  |
| mime | 0.3.18 | MIT OR Apache-2.0 | in the app |  |
| miniz_oxide | 0.8.9 | MIT OR Zlib OR Apache-2.0 | build time |  |
| miniz_oxide | 0.9.1 | MIT OR Zlib OR Apache-2.0 | build time |  |
| mio | 1.2.6 | MIT | in the app |  |
| muda | 0.22.3 | Apache-2.0 OR MIT | in the app |  |
| new_debug_unreachable | 1.0.6 | MIT | in the app |  |
| num-conv | 0.2.2 | MIT OR Apache-2.0 | in the app |  |
| openssl-src | 400.1.0+4.1.0 | MIT/Apache-2.0 | build time |  |
| openssl-sys | 0.9.119 | MIT | in the app |  |
| option-ext | 0.2.0 | MPL-2.0 | in the app |  |
| parking_lot | 0.12.5 | MIT OR Apache-2.0 | in the app |  |
| parking_lot_core | 0.9.12 | MIT OR Apache-2.0 | in the app |  |
| percent-encoding | 2.3.2 | MIT OR Apache-2.0 | in the app |  |
| phf | 0.14.0 | MIT | in the app |  |
| phf_codegen | 0.14.0 | MIT | build time |  |
| phf_generator | 0.14.0 | MIT | build time |  |
| phf_macros | 0.14.0 | MIT | build time |  |
| phf_shared | 0.14.0 | MIT | in the app |  |
| pin-project-lite | 0.2.19 | Apache-2.0 OR MIT | in the app |  |
| pkg-config | 0.3.34 | MIT OR Apache-2.0 | build time |  |
| plist | 1.11.0 | MIT | in the app |  |
| png | 0.18.1 | MIT OR Apache-2.0 | build time |  |
| potential_utf | 0.1.6 | Unicode-3.0 | in the app |  |
| powerfmt | 0.2.1 | MIT OR Apache-2.0 | in the app |  |
| precomputed-hash | 0.1.1 | MIT | in the app |  |
| proc-macro2 | 1.0.107 | MIT OR Apache-2.0 | in the app |  |
| qrcode | 0.15.0 | MIT OR Apache-2.0 | in the app | yes |
| quick-xml | 0.42.0 | MIT | in the app |  |
| quote | 1.0.47 | MIT OR Apache-2.0 | in the app |  |
| raw-window-handle | 0.6.2 | MIT OR Apache-2.0 OR Zlib | in the app |  |
| regex | 1.13.2 | MIT OR Apache-2.0 | in the app |  |
| regex-automata | 0.4.19 | MIT OR Apache-2.0 | in the app |  |
| regex-syntax | 0.8.12 | MIT OR Apache-2.0 | in the app |  |
| rusqlite | 0.44.0 | MIT | in the app | yes |
| rustc_version | 0.4.1 | MIT OR Apache-2.0 | build time |  |
| rustc-hash | 2.1.5 | Apache-2.0 OR MIT | in the app |  |
| same-file | 1.0.6 | Unlicense/MIT | in the app |  |
| schemars | 0.8.22 | MIT | in the app |  |
| schemars_derive | 0.8.22 | MIT | build time |  |
| scopeguard | 1.2.0 | MIT OR Apache-2.0 | in the app |  |
| selectors | 0.41.0 | MPL-2.0 | in the app |  |
| semver | 1.0.28 | MIT OR Apache-2.0 | in the app |  |
| serde | 1.0.230 | MIT OR Apache-2.0 | in the app | yes |
| serde_core | 1.0.230 | MIT OR Apache-2.0 | in the app |  |
| serde_derive | 1.0.230 | MIT OR Apache-2.0 | build time |  |
| serde_derive_internals | 0.29.1 | MIT OR Apache-2.0 | build time |  |
| serde_json | 1.0.157 | MIT OR Apache-2.0 | in the app | yes |
| serde_repr | 0.1.21 | MIT OR Apache-2.0 | build time |  |
| serde_spanned | 1.1.3 | MIT OR Apache-2.0 | in the app |  |
| serde_with | 3.25.0 | MIT OR Apache-2.0 | in the app |  |
| serde_with_macros | 3.25.0 | MIT OR Apache-2.0 | build time |  |
| serde-untagged | 0.1.9 | MIT OR Apache-2.0 | in the app |  |
| serialize-to-javascript | 0.1.2 | MIT OR Apache-2.0 | in the app |  |
| serialize-to-javascript-impl | 0.1.2 | MIT OR Apache-2.0 | build time |  |
| servo_arc | 0.5.0 | MIT OR Apache-2.0 | in the app |  |
| sha2 | 0.11.3 | MIT OR Apache-2.0 | build time |  |
| shlex | 2.0.1 | MIT OR Apache-2.0 | build time |  |
| simd-adler32 | 0.3.10 | MIT | build time |  |
| siphasher | 1.0.6 | MIT OR Apache-2.0 | in the app |  |
| smallvec | 1.16.7 | MIT OR Apache-2.0 | in the app |  |
| socket2 | 0.6.7 | MIT OR Apache-2.0 | in the app |  |
| sqlcipher-src | 421.0.0+sqlcipher-4.21.0-sqlite-3.54.1-libtomcrypt-1.18.2 | MIT AND BSD-3-Clause AND blessing AND WTFPL | build time |  |
| stable_deref_trait | 1.2.1 | MIT OR Apache-2.0 | in the app |  |
| static_vcruntime | 3.0.0 | MIT OR Apache-2.0 OR Zlib | build time |  |
| string_cache | 0.11.0 | MIT OR Apache-2.0 | in the app |  |
| string_cache_codegen | 0.11.2 | MIT OR Apache-2.0 | build time |  |
| strsim | 0.11.1 | MIT | build time |  |
| syn | 2.0.119 | MIT OR Apache-2.0 | build time |  |
| syn | 3.0.10 | MIT OR Apache-2.0 | build time |  |
| synstructure | 0.14.0 | MIT | build time |  |
| tao | 0.38.0 | Apache-2.0 | in the app |  |
| tauri | 2.13.1 | Apache-2.0 OR MIT | in the app | yes |
| tauri-build | 2.8.1 | Apache-2.0 OR MIT | build time | yes |
| tauri-codegen | 2.8.1 | Apache-2.0 OR MIT | build time |  |
| tauri-macros | 2.8.1 | Apache-2.0 OR MIT | build time |  |
| tauri-runtime | 2.13.1 | Apache-2.0 OR MIT | in the app |  |
| tauri-runtime-wry | 2.14.0 | Apache-2.0 OR MIT | in the app |  |
| tauri-utils | 2.11.1 | Apache-2.0 OR MIT | in the app |  |
| tauri-winres | 0.3.7 | MIT | build time |  |
| tendril | 0.5.1 | MIT OR Apache-2.0 | in the app |  |
| thiserror | 2.0.24 | MIT OR Apache-2.0 | in the app |  |
| thiserror-impl | 2.0.24 | MIT OR Apache-2.0 | build time |  |
| time | 0.3.55 | MIT OR Apache-2.0 | in the app |  |
| time-core | 0.1.9 | MIT OR Apache-2.0 | in the app |  |
| time-macros | 0.2.32 | MIT OR Apache-2.0 | build time |  |
| tinystr | 0.8.5 | Unicode-3.0 | in the app |  |
| tokio | 1.55.0 | MIT | in the app |  |
| toml | 1.2.3+spec-1.1.0 | MIT OR Apache-2.0 | in the app |  |
| toml_datetime | 1.1.3+spec-1.1.0 | MIT OR Apache-2.0 | in the app |  |
| toml_parser | 1.1.7+spec-1.1.0 | MIT OR Apache-2.0 | in the app |  |
| toml_writer | 1.2.0+spec-1.1.0 | MIT OR Apache-2.0 | in the app |  |
| tray-icon | 0.27.0 | MIT OR Apache-2.0 | in the app |  |
| typeid | 1.0.3 | MIT OR Apache-2.0 | in the app |  |
| typenum | 1.20.1 | MIT OR Apache-2.0 | build time |  |
| unicode-ident | 1.0.27 | (MIT OR Apache-2.0) AND Unicode-3.0 | in the app |  |
| unicode-segmentation | 1.14.0 | MIT OR Apache-2.0 | in the app |  |
| url | 2.5.9 | MIT OR Apache-2.0 | in the app |  |
| urlpattern | 0.6.0 | MIT | in the app |  |
| utf_types | 1.0.0 | Apache-2.0 OR MIT | in the app |  |
| utf8_iter | 1.1.0 | Apache-2.0 OR MIT | in the app |  |
| uuid | 1.30.0 | Apache-2.0 OR MIT | in the app |  |
| vcpkg | 0.2.15 | MIT/Apache-2.0 | build time |  |
| version_check | 0.9.5 | MIT/Apache-2.0 | build time |  |
| vswhom | 0.1.0 | MIT | build time |  |
| vswhom-sys | 0.1.3 | MIT | build time |  |
| walkdir | 2.5.1 | Unlicense/MIT | in the app |  |
| web_atoms | 0.3.0 | MIT OR Apache-2.0 | in the app |  |
| web-time | 1.1.0 | MIT OR Apache-2.0 | in the app |  |
| webview2-com | 0.39.1 | MIT | in the app |  |
| webview2-com-macros | 0.8.1 | MIT | build time |  |
| webview2-com-sys | 0.39.1 | MIT | in the app |  |
| winapi-util | 0.1.11 | Unlicense OR MIT | in the app |  |
| window-vibrancy | 0.8.1 | Apache-2.0 OR MIT | in the app |  |
| windows | 0.61.3 | MIT OR Apache-2.0 | in the app | yes |
| windows | 0.62.2 | MIT OR Apache-2.0 | in the app |  |
| windows-collections | 0.2.0 | MIT OR Apache-2.0 | in the app |  |
| windows-collections | 0.3.2 | MIT OR Apache-2.0 | in the app |  |
| windows-core | 0.61.2 | MIT OR Apache-2.0 | in the app |  |
| windows-core | 0.62.2 | MIT OR Apache-2.0 | in the app |  |
| windows-future | 0.2.1 | MIT OR Apache-2.0 | in the app |  |
| windows-future | 0.3.2 | MIT OR Apache-2.0 | in the app |  |
| windows-implement | 0.60.2 | MIT OR Apache-2.0 | build time |  |
| windows-interface | 0.59.3 | MIT OR Apache-2.0 | build time |  |
| windows-link | 0.1.3 | MIT OR Apache-2.0 | in the app |  |
| windows-link | 0.101.0 | MIT OR Apache-2.0 | in the app |  |
| windows-link | 0.2.1 | MIT OR Apache-2.0 | in the app |  |
| windows-numerics | 0.2.0 | MIT OR Apache-2.0 | in the app |  |
| windows-numerics | 0.3.1 | MIT OR Apache-2.0 | in the app |  |
| windows-result | 0.3.4 | MIT OR Apache-2.0 | in the app |  |
| windows-result | 0.4.1 | MIT OR Apache-2.0 | in the app |  |
| windows-strings | 0.4.2 | MIT OR Apache-2.0 | in the app |  |
| windows-strings | 0.5.1 | MIT OR Apache-2.0 | in the app |  |
| windows-sys | 0.101.0 | MIT OR Apache-2.0 | in the app |  |
| windows-sys | 0.61.2 | MIT OR Apache-2.0 | in the app |  |
| windows-threading | 0.1.0 | MIT OR Apache-2.0 | in the app |  |
| windows-threading | 0.2.1 | MIT OR Apache-2.0 | in the app |  |
| windows-version | 0.1.7 | MIT OR Apache-2.0 | in the app |  |
| winnow | 1.0.5 | MIT | in the app |  |
| winreg | 0.56.0 | MIT | build time |  |
| writeable | 0.6.4 | Unicode-3.0 | in the app |  |
| wry | 0.58.2 | Apache-2.0 OR MIT | in the app |  |
| yoke | 0.8.4 | Unicode-3.0 | in the app |  |
| yoke-derive | 0.8.4 | Unicode-3.0 | build time |  |
| zerofrom | 0.1.8 | Unicode-3.0 | in the app |  |
| zerofrom-derive | 0.1.8 | Unicode-3.0 | build time |  |
| zerotrie | 0.2.5 | Unicode-3.0 | in the app |  |
| zerovec | 0.11.9 | Unicode-3.0 | in the app |  |
| zerovec-derive | 0.11.7 | Unicode-3.0 | build time |  |
| zlib-rs | 0.6.10 | Zlib | build time |  |
| zmij | 1.0.23 | MIT | in the app |  |

## 7. Added in A1a (approved by Nitin, 25 Dec 2026)

The counter app lives in `counter/`; its lock file is `counter/src-tauri/Cargo.lock`. A1a takes only what it needs from §1: `tauri`, `tauri-build`, `serde` and `serde_json`. `rusqlite`, `windows` and `qrcode` join when A1b, A3 and A4 use them.

| Crate or tool | Version | Licence | What it is for |
| --- | --- | --- | --- |
| tauri-plugin-single-instance | 2.5.5 | Apache-2.0 OR MIT | One app per Windows user: a second launch focuses the open window (ADR 0047 §2). It brings `tracing` 0.1.45, `tracing-core` 0.1.37 and `tracing-attributes` 0.1.32 (all MIT) into a Windows build. Its Linux D-Bus crates (`zbus` and others) appear in the lock file but aren't compiled for Windows. |
| cargo-deny | 0.22.3 | MIT OR Apache-2.0 | CI only, not shipped: licences, advisories, bans and sources (`counter/src-tauri/deny.toml`). Installed with `cargo install cargo-deny --locked --version 0.22.3`. |

A Windows build of A1a compiles 225 crates (`cargo deny list`). Besides the rows above, `cc` moved from 1.15.0 to 1.16.0 (build time only, MIT OR Apache-2.0). The same five MPL-2.0 crates as in §3 are flagged by CI.

On the dev PC (no global installs): cargo-deny 0.22.3 went into the D: cargo home (`D:\Software\rust\cargo\bin`), and rustup added the toolchain named `1.101.0` (the version already installed as stable) because `rust-toolchain.toml` pins it by number.

## 8. Added in A1b-2

| Crate | Version | Licence | What it is for |
| --- | --- | --- | --- |
| windows | 0.62.2 | MIT OR Apache-2.0 | The print service's Win32 calls (ADR 0047 §5): the spooler, the default printer, the list of printers, the foreground window, `BCryptGenRandom` and the local time. Features: `Win32_Foundation`, `Win32_Graphics_Gdi` (needed by `OpenPrinterW`), `Win32_Graphics_Printing`, `Win32_Security`, `Win32_Security_Cryptography`, `Win32_System_LibraryLoader` (the minimised-window test only), `Win32_System_SystemInformation` and `Win32_UI_WindowsAndMessaging`. |

§1 named 0.61.3, "the same version Tauri uses". Tauri 2.13.1 actually compiles 0.62.2; pinning 0.61.3 added nine packages to the lock file, so A1b-2 pins 0.62.2, which adds no package (one line in `Cargo.lock`). A3's CNG and DPAPI calls will add features to this same crate.

## 9. Added in A1c (approved by Nitin, 25 Dec 2026)

| Package or tool | Version | Licence | What it is for |
| --- | --- | --- | --- |
| @tauri-apps/cli | 2.13.1 | Apache-2.0 OR MIT | Builds the installer (`tauri build`); a dev dependency of `counter/`, never shipped. npm installs one native binary for the machine: `@tauri-apps/cli-win32-x64-msvc` on Windows, `@tauri-apps/cli-linux-x64-gnu` in CI's Linux jobs. Its bundler is tauri-bundler 2.11.1. |
| NSIS | 3.13 | zlib/libpng (some parts bzip2, CPL) | Compiles the installer. Fetched by `counter/scripts/bundler-tools.ps1` into `%LOCALAPPDATA%\tauri\NSIS-3.13`. Not shipped; the installer's stub is NSIS's own, under its zlib/libpng licence. |
| nsis_tauri_utils | 0.6.1 | Apache-2.0 OR MIT | Tauri's NSIS plugin (process checks, the WebView2 download). Into `%LOCALAPPDATA%\tauri\NSIS-plugins\nsis_tauri_utils-0.6.1`. The x86-unicode DLL runs inside the installer. |

The files, from the addresses tauri-bundler 2.11.1 holds, with its hashes:

| File | From | Size | SHA-256 |
| --- | --- | --- | --- |
| `nsis-3.13.zip` | `https://github.com/tauri-apps/binary-releases/releases/download/nsis-3.13/nsis-3.13.zip` | 2,363,925 bytes | `ba63dffc4410ee89193e1cb5a41989991bd77c61068da17e3156d136b7b0b3d8` (SHA-1 `db14f8af2ea346b786c6ae19343f61aaf5e09b8e`, the one the bundler checks) |
| `nsis_tauri_utils.zip` | `https://github.com/tauri-apps/nsis-tauri-utils/releases/download/nsis_tauri_utils-v0.6.1/nsis_tauri_utils.zip` | 61,899 bytes | `83aede92017ac290a7f2bd606b01950cab2c0e88093d5f2dc9d2ae83bd94db96` |
| `Plugins/x86-unicode/nsis_tauri_utils.dll` | inside the above | | `fc918620b9b0cf5166bf2d341e961c60a10b27161f668225e6bff41e5371a8b9` |
| `Plugins/amd64-unicode/nsis_tauri_utils.dll` | inside the above | | `5dc24f5ceb783d7e90bfbe62548cfbb059b1cb9ad7618cbdbfa28fa5d3b992d6` |
| `Plugins/x86-ansi/nsis_tauri_utils.dll` | inside the above | | `f4987cf181a1b52dcdce0fc0ce5e1674bee9b6d10bda9bfd69e136b36d517014` |

**Why a script fetches them.** On the dev PC the bundler's own download (its `ureq` client) timed out in six builds in a row (four on NSIS, two on the plugin), while curl fetched the same files in about 2 seconds. With the files in place the bundler downloads nothing. The script downloads from the same addresses, refuses a file whose SHA-256 differs, and checks the DLLs the bundler checks. CI's release workflow runs it too, so a build never depends on that client. Unpacked, the tools take 6.9 MB.

**The first installer** (25 Dec 2026, version 0.1.0, unsigned): `Local POS Counter_0.1.0_x64-setup.exe`, 1,318,002 bytes. makensis gave one warning, `choowHowToInstall`, a misspelling in Tauri's own template that its source notes and that changes nothing.

On the dev PC: Node 24.22.3 with npm 11.19.1 (CI's versions) in `D:\Software\nvm\v24.22.3`, 107 MB, not the active Node; it wrote the lock file. npm 11's `install -w counter` stops on this tree with "Cannot read properties of null (reading 'location')" (a workspace filter bug), so the lock file was written with `--package-lock-only` and installed with a plain `npm install`, which added only the CLI and its binary.

### The updater (approved by Nitin, 26 Dec 2026)

`tauri-plugin-updater` 2.14.1 (Apache-2.0 OR MIT), with `default-features = false` and the features `native-tls` and `system-proxy`. Version 3 is in alpha. Its crates were downloaded into `D:\Software\rust\cargo\registry` (`cargo fetch` takes every platform's; only the Windows ones compile).

It adds **41 crates** to a Windows build (227 before, 268 after; none removed): 38 in the app, 3 at build time only. All permissive, none MPL, GPL or LGPL:

| Licence | Crates |
| --- | --- |
| MIT OR Apache-2.0 (as written, in either order, or `MIT/Apache-2.0`) | atomic-waker 1.1.2, autocfg 1.5.2 (build), futures-channel, futures-core, futures-io, futures-macro (build), futures-sink, futures-task, futures-util (all 0.3.34), hashbrown 0.12.3, httparse 1.10.1, hyper-tls 0.6.0, indexmap 1.9.3, ipnet 2.12.3, native-tls 0.2.18, once_cell 1.21.4, reqwest 0.13.5, rustls-pki-types 1.16.0, tauri-plugin 2.8.1 (build), tauri-plugin-updater 2.14.1, tempfile 3.27.0, windows-registry 0.101.0, windows-result 0.101.0, windows-strings 0.101.0, zeroize 1.9.2 |
| MIT | http-body 1.1.0, http-body-util 0.1.5, hyper 1.13.1, hyper-util 0.1.22, minisign-verify 0.3.2, schannel 0.1.31, slab 0.4.12, tokio-native-tls 0.3.1, tokio-util 0.7.20, tower 0.5.3, tower-http 0.6.11, tower-layer 0.3.3, tower-service 0.3.3, try-lock 0.2.5, want 0.3.2 |
| Apache-2.0 | sync_wrapper 1.0.3 |

`native-tls` on Windows is `schannel`, the system's own TLS, so no `rustls`, `ring` or OpenSSL comes in for updates. `hashbrown` 0.12, `indexmap` 1.9 and the `windows-*` 0.101 crates are second versions beside ones already in the tree; `deny.toml` reports duplicates and doesn't refuse them. cargo-deny 0.22.3 in CI (run 51861881818, 26 Dec 2026): advisories ok, bans ok, licences ok, sources ok. It warns of duplicates for getrandom, hashbrown, indexmap, miniz_oxide, syn, windows-link, windows-result, windows-strings and windows-sys, and flags the same five MPL-2.0 crates as before (cssparser, cssparser-macros, dtoa-short, option-ext, selectors); the updater adds none.

### The licence-notice tool (approved by Nitin, 26 Dec 2026)

| Tool | Version | Licence | What it is for |
| --- | --- | --- | --- |
| cargo-about | 0.9.3 | MIT OR Apache-2.0 | Writes the crates' part of `counter/src-tauri/THIRD-PARTY-NOTICES.txt` (ADR 0047 §10). Not shipped. Installed with `cargo install cargo-about --locked --version 0.9.3 --features cli`: in 0.9.3 the binary needs the `cli` feature, without which the install compiles and installs nothing. On the dev PC in `D:\Software\rust\cargo\bin` (14 MB); on the Windows runner at each release build, cached. |

ClearlyDefined support was removed from cargo-about before 0.9, so it reads licence texts only from the crates' own files: nothing is fetched. The first file (26 Dec 2026) names all 169 crates the Windows app ships, 7 npm packages (`@tauri-apps/api`, `clsx`, `react`, `react-dom`, `scheduler`, `tailwind-merge`, and `tailwindcss` for the CSS it generates) and the installer's NSIS 3.13 and `nsis_tauri_utils` 0.6.1. `cargo metadata` would count 4 more crates (`tray-icon` and `futures-io`, which never compile, and `indexmap` 1.9.3 and `hashbrown` 0.12.3, which only `tauri-macros` uses in the compiler), so the CI check uses `cargo tree`, as cargo-about does.

## 10. Added in A3-1 (approved by Nitin, 26 Dec 2026)

The encrypted local database (ADR 0047 §7, as built, A3-1). One line in `Cargo.toml`, `rusqlite = { version = "=0.44.0", features = ["bundled-sqlcipher-vendored-openssl"] }`, brings in what §1 listed for it:

| Crate | Version | Licence | What it is for |
| --- | --- | --- | --- |
| rusqlite | 0.44.0 | MIT | SQLite from Rust, in the app |
| libsqlite3-sys | 0.41.0 | MIT | Its C bindings; its build script compiles SQLCipher, in the app |
| sqlcipher-src | 421.0.0+sqlcipher-4.21.0-sqlite-3.54.1-libtomcrypt-1.18.2 | MIT AND BSD-3-Clause AND blessing AND WTFPL | Build time: SQLCipher 4.21.0's and SQLite 3.54.1's C sources, compiled into the exe. libtomcrypt (WTFPL) is in the crate but never compiled: SQLCipher uses OpenSSL here. `deny.toml` allows "blessing" and "WTFPL" for this crate only. |
| openssl-src | 400.1.0+4.1.0 | MIT/Apache-2.0 | Build time: OpenSSL 4.1.0's C sources (Apache-2.0), compiled into the exe for SQLCipher. No release goes to a real shop below 4.1.2 (ADR 0047 §9). |
| openssl-sys | 0.9.119 | MIT | Already in the lock file; now compiled for Windows, to link the OpenSSL above |
| hashlink | 0.12.3 | MIT OR Apache-2.0 | rusqlite's statement cache, in the app |
| fallible-iterator | 0.3.0 | MIT/Apache-2.0 | in the app |
| fallible-streaming-iterator | 0.1.9 | MIT/Apache-2.0 | in the app |

The lock file also gains three entries that never compile for Windows: `rsqlite-vfs`, `sqlite-wasm-rs` and a second `sqlcipher-src` (422.0.0, WebAssembly only). `windows` 0.62.2 needed no new feature: CNG, DPAPI and crypt32's key import are all in `Win32_Security_Cryptography`, and `LocalFree` in `Win32_Foundation`.

SQLCipher's, SQLite's and OpenSSL's own licence texts go into section 4 of `THIRD-PARTY-NOTICES.txt`, read from these build crates' sources; cargo-about leaves build crates out.

**Perl.** OpenSSL's build configures with a native Windows Perl. On the runners, `OPENSSL_SRC_PERL` names Strawberry Perl (`C:\Strawberry\perl\bin\perl.exe`), since bash finds Git's MSYS Perl first. On the dev PC, XAMPP's Perl 5.32.1 (`D:\php\perl\bin`) goes on the cargo process's PATH only, as in C0. No NASM: OpenSSL is built without assembly.
