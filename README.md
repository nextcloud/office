# Office

A Nextcloud app that integrates Euro-Office as a WOPI host, providing a full-page
editor and a document hub. Nextcloud acts as the WOPI host (file storage, token
authority, lock manager); Euro-Office acts as the WOPI client (rendering, editing).

---

## Features

- **Full-page editor** at `/apps/office/open?fileId=N`
- **Document overview** — browse, filter, search, and create office documents
- **WOPI host implementation** — see [WOPI spec compliance](#wopi-spec-compliance) below
- **Files app integration** — DEFAULT file action for all MIME types advertised by the editor; before its discovery is stored, for the OOXML and ODF documents, spreadsheets and presentations, and opening one fetches it
- **Public share support** — guest tokens for link-share access
- **Range reads** — partial file delivery via HTTP Range for large documents
- **Conflict-free close** — editor close returns the user to the overview via `history.back()`

---

## Local development

### Requirements

- [nextcloud-docker-dev](https://github.com/juliushaertl/nextcloud-docker-dev)
- Nextcloud 36
- Node ≥ 24 / npm ≥ 11
- Euro-Office server reachable from the NC container

### 1. Mount the app into the container

Add to `nextcloud-docker-dev/docker-compose.override.yml`:

```yaml
services:
  nextcloud:
    volumes:
      - /path/to/office:/var/www/html/apps-extra/office
```

Restart the container after saving.

### 2. Enable the app

```bash
docker compose exec --user www-data nextcloud php occ app:enable office
```

Editing stays off until the switch to this app is made. Once the editor server is
set up (Administration settings > Connected accounts > Nextcloud Office, or
`occ office:setup`), run:

```bash
docker compose exec --user www-data nextcloud php occ office:switch --confirm
```

It disables richdocuments, eurooffice, onlyoffice and officeonline where they are
enabled; without `--confirm` it only lists what it would do. An existing install,
including one that already edits with this app, needs this once after upgrading to
a version with the switch: nothing turns editing on by itself. Enabling one of those
apps again afterwards is the rollback, and `--confirm` leaves it alone unless given
`--reapply`. Only one run may be active at a time: where several containers start
together, let one of them run it. To develop next to one of them instead, set
`'office.dev_allow_alongside_legacy_apps' => true` in config.php; the admin overview
warns while it is set.

eurooffice-nextcloud is also called "Nextcloud Office" and has an admin section of
that name; this app's settings are the "Nextcloud Office" heading under Connected
accounts.

### 3. Build the frontend

```bash
npm ci
npm run build      # one-off build
npm run watch      # rebuild on file changes
```

Always build with `npm ci` (not `npm install`) so your local bundle matches
the committed `package-lock.json`. `npm install` can pull newer transitive
deps and make a trivial change churn unrelated `@nextcloud/vue` CSS.

### 4. Running tests

```bash
nvm use             # pins Node 24 — Node 25's native localStorage global
                     # silently breaks jsdom under Vitest
npm run test:unit         # one-off run
npm run test:unit:watch   # watch mode
```

Vitest + `@vue/test-utils` + jsdom, configured in `vitest.config.ts`
(standalone from `vite.config.ts` — no shared build config to keep in
sync). `vitest.setup.ts` provides shared mocks for the Nextcloud globals
every component needs outside a running NC page
(`@nextcloud/l10n`/`auth`/`initial-state`/`router`) plus a `ResizeObserver`
stub. `src/test-utils/fixtures.ts` has `makeNode()`/`makeCreator()` factories
for building test data. CI runs the suite on PRs via `test-unit.yml`.

End-to-end tests use Playwright and need Docker:

```bash
npx playwright install chromium
npm run build
npm run test:e2e
```

`playwright/start-nextcloud-server.mjs` starts a Nextcloud server (master)
with this app, Text and richdocuments, plus a Collabora CODE container on
port 9980. When both are already running they are reused, so
`npm run start:nextcloud` in a second terminal speeds up repeated runs.
`COLLABORA_PORT` changes the Collabora host port; `RICHDOCUMENTS_PATH` and
`TEXT_PATH` point at local checkouts (with built `js/` and `vendor/`) instead
of the app store release and Text main. Example files live in
`playwright/support/files/`. CI runs the suite via `playwright.yml`.

`npm run test:e2e:euro-office` runs `playwright/e2e-euro-office/` instead:
this app is the WOPI host and a Euro-Office container on port 9981
(`EURO_OFFICE_PORT`) the editor, without richdocuments and Collabora. To reuse
a running server for this suite, start it with
`OFFICE_E2E_EDITOR=euro-office npm run start:nextcloud`: a plain
`npm run start:nextcloud` starts Collabora, which this suite doesn't reuse, so
the run recreates the Nextcloud container.

`npm run test:e2e:office-collabora` runs `playwright/e2e-office-collabora/`: this app is the WOPI host and a Collabora container on port 9982 (`COLLABORA_PORT`) the editor, without richdocuments. Collabora runs without auto-save or idle save and refreshes its WOPI lock every 5 seconds. To reuse a running server, start it with `OFFICE_E2E_EDITOR=office-collabora npm run start:nextcloud`. Both Collabora suites use the image pinned in `playwright/collabora/Dockerfile`.

The editor containers are named after the Nextcloud container, which `@nextcloud/e2e-test-server` names after the checkout's folder, and a run removes only the editor container it started. `NEXTCLOUD_PORT`, `COLLABORA_CONTAINER` and `EURO_OFFICE_CONTAINER` change the Nextcloud port and the editor names. Stacks from two checkouts still can't run at the same time: every Nextcloud start removes the `apps_writable` volume they share, which fails while another stack uses it.

PHP tests:

```bash
composer test:unit          # PHPUnit against the OCP stubs, no server needed
composer test:integration   # against a running Nextcloud with this app enabled
OFFICE_IT_CONTAINER=nextcloud tests/run-integration.sh   # from the host, in the dev container
```

The integration runner takes `OFFICE_TEST_BASE_URL` (the URL the server answers on,
default `http://localhost`) and `NEXTCLOUD_ROOT` (default `/var/www/html`). It starts
its own stub editor, so no Euro-Office is needed. For the run it points `wopi_url` at
the stub, makes the switch (`editing_activated`), and clears `public_wopi_url`,
`callback_url` and `wopi_allowlist`, and puts them back when phpunit exits; an interrupted run (Ctrl-C) leaves them changed. With
`overwritehost` or `overwriteprotocol` set, `OFFICE_TEST_BASE_URL` must match them, or
the signed WOPI requests get 500.

`tests/validator/run.sh` runs Microsoft's
[WOPI validator](https://github.com/microsoft/wopi-validator-core) against the WOPI
endpoints, with the same environment as the integration runner plus `OFFICE_APP_DIR`
(the app inside `OFFICE_IT_CONTAINER`, default `/var/www/html/apps-extra/office`).
It needs Docker and a test instance without an editor server, never a real one. The
validator signs its requests with two proof keys made for the run, which office reads
as it would an editor's discovery. For the run it also installs the app in
`tests/validator/office_validator` into the server's `apps/`, which adds DeleteFile;
it is removed on exit, but a killed run leaves it enabled until the next run. The run
turns editing on, with a placeholder `wopi_url` and the test proof keys, and leaves
them set. CI fails when a test fails that isn't in `tests/validator/known-failures.txt`,
or when a listed test no longer fails. It also lists the skipped tests per
CheckFileInfo property the app doesn't advertise: the backlog of WOPI features it
doesn't offer. Extra arguments go to the validator, e.g.
`tests/validator/run.sh -n CheckFileWithInvalidAccessToken` runs one test without comparing.

### 5. Committing changes

Commit **source only** (`src/`, `lib/`, …) — do **not** commit the built
`js/`+`css/` bundle. `npm run build`/`watch` regenerates those locally for
testing; leave them uncommitted (`git add src/…`, then `git restore js css`
when you're done). A pre-commit hook (`.githooks/pre-commit`, wired via the
`prepare` npm script — run `npm install`/`npm ci` at least once to activate
it) blocks staged `js/`/`css/` changes locally as a safety net.

CI (`npm-build`) will fail your PR with *"Please recompile and commit the
assets"* — that's expected for a source-only PR. A maintainer then comments
`/compile` on the PR and the `nextcloud-command` bot builds and pushes the
recompiled assets as a `chore(assets): Recompile assets` commit.

---

## How it works

### WOPI flow

```
Browser                  NC (WOPI host)                  Euro-Office (WOPI client)
   |                          |                                   |
   |  GET /apps/office/open   |                                   |
   |------------------------->|                                   |
   |                          | mint WOPI token (WopiTokenIssuer) |
   |                          | build editor URL with wopisrc     |
   |   editor iframe / page   |                                   |
   |<-------------------------|                                   |
   |                          |  GET /wopi/files/{id}?token=...  |
   |                          |<----------------------------------|
   |                          |  CheckFileInfo response           |
   |                          |---------------------------------->|
   |                          |  GET /wopi/files/{id}/contents   |
   |                          |<----------------------------------|
   |                          |  file bytes                       |
   |                          |---------------------------------->|
   |   ← editing session →    |                                   |
   |                          |  POST /wopi/files/{id}/contents  |
   |                          |<----------------------------------|
   |                          |  204 No Content                   |
   |                          |---------------------------------->|
```

### Key classes

| Class | Responsibility |
|---|---|
| `EditorController` | Renders editor page; mints WOPI token; builds editor URL from discovery XML |
| `WopiController` | WOPI protocol endpoint — handles all `/wopi/files/` requests |
| `WopiAccessResolver` | Resolves a token to its file and current rights; share-link tokens through the live share |
| `WopiProofMiddleware` / `WopiProofVerifier` | Require the editor's proof signature when discovery publishes keys |
| `WopiAllowlistMiddleware` | Optional `wopi_allowlist` of editor addresses for the WOPI endpoints |
| `WopiTokenIssuer` | Opens WOPI sessions for users and share links: stores the session and hands out its access token once |
| `DiscoveryService` | Stores the editor's discovery XML (fetched in the background by `RefreshDiscoveryJob`; Files pages never fetch, opening a file fetches once if nothing is stored); resolves MIME → action URL |
| `ShareController` | Issues guest tokens for public share links |
| `WopiMapper` / `WopiLockMapper` | Persistence for WOPI tokens and file locks |
| `CleanupJob` | Background job — expires stale locks and tokens |

---

## Who may call the WOPI endpoints

The WOPI routes are public: the access token authorises the request. Because the token
is in the page of whoever opened the document, the app also checks the caller:

- **Proof keys.** When the editor's discovery publishes a `<proof-key>`, every WOPI
  request must carry a valid `X-WOPI-Proof` / `X-WOPI-ProofOld` signature and an
  `X-WOPI-TimeStamp` no older than 20 minutes, or it gets 500. Collabora always signs;
  Euro-Office signs when its WOPI keys are configured (its images generate them with
  `WOPI_ENABLED=true`, the same switch that turns WOPI on). Once the editor at an
  address has published keys, a discovery without them from that address is only
  accepted when an admin saves the Nextcloud Office settings, so a fetch that reached
  something else can't switch the check off. At a new address, also one set with
  `occ config:app:set`, an editor without keys is accepted, with the warning below.
  Only one editor's keys are remembered: an address used before counts as new once
  another has been read or saved in between.
  The integration tests run against a stub editor that publishes a proof key and signs
  their requests.
- **Allowlist.** `occ config:app:set office wopi_allowlist --value="10.0.0.0/24 192.0.2.7"`
  restricts the WOPI endpoints to those addresses (IPs or CIDR ranges); empty leaves
  them open.

With neither, the admin page shows a warning. The keys are remembered in app config with
the address of the editor they came from, and stored again each time its discovery is
read; a proof that doesn't verify triggers one reread (at most once a minute) to pick up
regenerated keys. Verification uses the phpseclib 3 that Nextcloud ships.

A request is also only answered once keys, or their absence, are stored for the
configured editor server's address. With no address, or with a new address whose
discovery hasn't been read yet, a request with a valid token gets 503.

---

## Editor integration

The overview opens files via NC's file shortlink (`/f/{fileid}`), which
redirects to the Files app and triggers the default file action for the
installed office editor.

To inject a custom editor URL, a backend component can call
`provideInitialState('office', 'editor-url', $url)` before the page renders.
The frontend reads this via `loadState('office', 'editor-url', null)` and, when
present, navigates directly to that URL instead of `/f/{fileid}`.

---

## WOPI spec compliance

### Operations

| Operation | `X-WOPI-Override` | Status | Notes |
|---|---|---|---|
| CheckFileInfo | — | ✅ | `GET /wopi/files/{id}` |
| GetFile | — | ✅ | `GET /wopi/files/{id}/contents`; HTTP Range supported |
| PutFile | — | ✅ | `POST /wopi/files/{id}/contents`; lock-enforced, optimistic version check, quota check |
| Lock | `LOCK` | ✅ | |
| Unlock | `UNLOCK` | ✅ | |
| RefreshLock | `REFRESH_LOCK` | ✅ | |
| GetLock | `GET_LOCK` | ✅ | |
| UnlockAndRelock | `LOCK` + `X-WOPI-OldLock` | ✅ | |
| RenameFile | `RENAME_FILE` | ✅ | Authenticated users only; a taken name gets the next free one, a name that isn't allowed returns 400 + `X-WOPI-InvalidFileNameError` |
| PutRelativeFile | `PUT_RELATIVE` | ✅ | Authenticated users who may download the file; a suggested name is repaired and gets the next free one, an exact name that is taken returns 409 (or 501 when overwriting is asked for) |
| DeleteFile | `DELETE` | — | Deletion is handled by NC outside WOPI |

### CheckFileInfo capability flags

| Flag | Value | Notes |
|---|---|---|
| `SupportsUpdate` | `true` | PutFile is implemented |
| `SupportsLocks` | `true` | Locks are stored by the app (`office_wopi_locks`), independent of any NC lock provider |
| `SupportsGetLock` | `true` | GetLock is implemented |
| `SupportsExtendedLockLength` | `true` | `lock_id` column is `VARCHAR(1024)` |
| `SupportsRename` | `true` | RenameFile is implemented; whether a session may use it is `UserCanRename` |
| `UserCanRename` | per request | `true` while the session's user may rename the file; `false` for share-link tokens, including logged-in users whose only access is the link |
| `UserCanNotWriteRelative` | per request | `false` for users who may download the file; `true` for share-link tokens |
| `UserCanWrite` | per request | the session's current right to write, never more than when it was opened; also `false` while a lock in Files held by someone else would stop the save |
| `IsAnonymousUser` | per session | `true` when no Nextcloud user is behind the session (anonymous share-link visitors) |
| `HasContentRange` | `true` | partial file reads via HTTP Range are supported |
| `HideExportOption` | per request | `true` when the session may not export: its share forbids downloads or, for a link, hides them |
| `DisablePrint` | per request | `true` when the session may not print, by the same rule |
| `DisableExport` | per request | as `HideExportOption` |

---

## Locks in Files

With [files_lock](https://github.com/nextcloud/files_lock) enabled, a document being edited is also locked in Files, by office, so other apps and sync clients can't write to it. The lock goes when the editor closes the document, or within a few minutes of the editor's own lock running out (30 minutes after its last renewal).

- **`lock_timeout` of files_lock:** leave it at the default (locks don't expire) or set at least 30 minutes. With a shorter time the lock in Files can run out between two renewals, and others can write to the open document until the next one.
- **Disabling office:** `occ app:disable office` releases its locks in Files, but not in maintenance mode, where no app is loaded. Those locks stay until office is enabled again and its background job has run, or until `occ files:lock --unlock <fileId>` removes them one by one.

---

## Public share support

Share link visitors (`/s/{token}`) receive a share-link WOPI token via `ShareController`,
bound to the share. File access, locking, and `CheckFileInfo` flags (`HideExportOption`,
`DisablePrint`, `UserCanWrite`, etc.) follow the share's current permissions and
`hide_download` flag on every request.

**Known gaps:**

- **KG1** — Password-protected shares: users must authenticate at `/s/{token}` before
  navigating to the editor.
- **KG2** — Authenticated users arriving through share links get a user token when the
  file is in their own folder, and otherwise a share-link token that names them (after the
  link password, if the share has one). Versions and activity don't record them as the
  author yet: WOPI requests set no user scope.
- **KG3** — Federated/remote shares not tested.

---

## Frontend architecture

The overview page, from request to view:

```
/apps/office
└── PageController::index()            Renders the SPA shell
    └── main.ts                        Mounts App.vue and installs router.ts
        └── views/OfficeOverview.vue   Rendering states + wiring (the "launchpad")
```

Code under `src/` is split by the kind of unit, each with its spec next to it
(`*.spec.ts`):

| Folder | Holds | Example |
| --- | --- | --- |
| `views/` | Pages the router shows | `OfficeOverview.vue` |
| `components/` | Markup with a name of its own | `FileCard.vue` |
| `composables/` | Reactive state, with the watchers, listeners and lifecycle hooks that serve it, built on `@vueuse/core` where it fits | `useScrollArrows.ts` |
| `services/` | Calls to the server, and stored preferences | `officeFiles.ts` |
| `utils/` | Functions with no reactivity and no server calls | `fileFilters.ts` |

"Separate concerns by default" in `AGENTS.md` says how to split a component
that grows.
---

## Backend architecture notes

The WOPI token row (`oc_office_wopi`) stamps `canwrite` and `hideDownload` when the
token is issued. `WopiAccessResolver` resolves each request's file and effective
rights: user tokens through the editor's own folder; share-link tokens (with a
`share_token`) through the live share, as richdocuments does, so deleting, expiring
or narrowing a share takes effect on the next WOPI request rather than when the
token expires (10 h).
