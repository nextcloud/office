# Editing documents through WOPI: how it works

This document was checked against commit `75e4d2dbeb84d2768c83203880efacd5e3c488c1` on `feat/wopi-eo`, which isn't released and needs Nextcloud 36. A pull request that changes behaviour described here updates it.

[design.md](design.md) has the rules, decisions and terms, and what "measured" and "read" mean. The [README](../README.md) covers installation and tests.

## The path of one document

### Is editing on?

`EditingAvailability` decides this for the whole app: it needs an editor address, a run of `occ office:switch --confirm`, and richdocuments, eurooffice, onlyoffice and officeonline disabled (unless a developer setting allows them).

`SwitchPreflight` refuses the switch while restrictions that office can't yet enforce are in use. If editing goes off, open sessions become read-only but can still release their locks.

### Opening

`DiscoveryService` stores the editor's discovery and rereads it in the background. Pages don't wait for it, except that opening a file fetches it if none is stored.

Files offers to open a file by the extension of its name, which is also what the server goes by when it opens it: the extensions for which discovery has an edit, view or comment action, kept next to the stored discovery. `.fb2` is left out where the editor would edit it, because Euro-Office's format list marks editing it as lossy (read; a loss was measured on 9.3.10). The capabilities list the server's MIME types for those extensions, so a client that goes by type alone can also offer a file that won't open. A save damages some of the types offered for editing ([limits](#the-limits-that-matter-most)).

`EditorController` opens a file for a user and `ShareController` for a link visitor. A logged-in visitor who already has the file in their own folders gets a normal session, and anyone else gets one bound to the link. A changed link password ends the link's sessions.

Before a session that could write is issued for a `dbf`, `dotm`, `epub`, `fb2`, `html`, `potm`, `ppsm`, `slk`, `xlsb` or `xltm` file that the editor would edit, both controllers show a page asking whether to open it read-only or to edit it anyway (`EditWarning`). Whether it could write goes by the user's own path to the file where they have one, and otherwise by the link's permission, even if the file itself is read-only. Unless the address already carries an answer, the page comes instead of the editor page at every such opening, so there is no session and no token until then. The answer is the address's `mode`: `view` issues a session without the write right, `edit` one with the person's own rights. The editor page takes `mode=edit` out of its address once it has loaded, so reloading or passing on the address asks again, while `mode=view` stays. A link visitor meets the page after the link password, and a warned opening takes two of the 30 requests a minute that an anonymous address has for link openings. The `Url` that PutRelativeFile returns carries a token and so doesn't pass the page; its `HostEditUrl` does.

`WopiTokenIssuer` creates the session, a row in `office_wopi`, which lasts 10 hours. The session also has a field for the editor connection, which nothing reads yet.

The file's WOPI address ends in `{fileid}_{instanceid}` (Euro-Office 9.3 tells documents apart by that last part, read). Two servers sharing an editor never give a file the same address as long as their instance ids differ; a test server cloned from another is the usual exception. The gate takes only the exact address of the token's file.

The update that adds this ending, and a later change of `instanceid`, change every address: a document that is still open then can't be saved, so close documents first.

`EditorActionChooser` picks the editor's action, `EditorLaunchSettingsResolver` adds language and theme, and `Editor.vue` posts the token to the editor's frame, so it never appears in the page's address.

`PreferredFileNode` picks the first writable path to a file, at opening and on every later request.

### Who may call

Editor requests go to `WopiController` and carry no Nextcloud login. Middleware checks them in this order:

1. `WopiAllowlistMiddleware`: the caller's address, if a list is set. Others get 403.
2. `WopiProofMiddleware`: is the editor known, and did it sign the request? See below.
3. `WopiGateMiddleware`: token, file and the right the operation needs. Each method declares that right with `WopiEndpoint` or `WopiOverrideEndpoint`; a method without one is refused.

An editor is known once discovery has been read from the configured address. That read stores the address and the editor's proof keys, or the fact that it has none. Later successful reads update them, except in the last case below.

- **Editor not known** (no address is set, or discovery hasn't been read from it yet): the request gets 503, which neither editor takes for a deleted file or an ended session (read). `office:check` reports both causes, the setup checks in the admin overview only the second.
- **Editor with keys:** a request that isn't signed with them, or is older than 20 minutes, gets 500, as WOPI asks.
- **Editor without keys:** the request goes on to the gate, and the setup checks warn unless an address list is set.
- **Editor that had keys and now publishes none at the same address:** the old keys stay in force until an administrator saves the settings again or runs `occ office:setup --accept-unsigned-discovery`. Only one editor's keys are remembered, so an address used before counts as new once another has been read or saved in between.

Office reads discovery again before deciding in three cases: the editor isn't known, a recent request's signature doesn't match the stored keys, or a signed request comes from an editor stored as having none. It does that at most once a minute per installation. A request without a valid token causes no such read and gets 401 from the gate.

The gate answers through `WopiRequestRefused`:

| Status | When |
|---|---|
| 401 | The token is unknown or expired |
| 403 | The session lacks the right |
| 404 | The token belongs to another file, the address doesn't end in the file's own `{fileid}_{instanceid}`, or the file, share or person is out of reach. A deleted file gives 401 instead, because deleting it ends its sessions |
| 500 | Something failed unexpectedly while the request was checked |
| 501 | We don't offer the operation |
| 503 | The storage is unavailable, the folder for a rename or a copy stays busy, or [a file to be saved stays in use](#saving). Only the last one comes with `Retry-After` |

`WopiController` itself answers lock conflicts (409), bad input (400), an empty save without a length (411), a file larger than the editor accepts (412), full storage (507), and 500 if an operation fails unexpectedly. `SaveFailureMiddleware` records refused saves for the administrator. A save that got 503 counts only until a later save of the same file is stored, or the file is deleted (`PostponedSaves`).

### Rights

`WopiAccessResolver` turns a session into a file and a set of `WopiRight`, from the person's or link's current permissions under the [ceiling](design.md#other-decisions) stored at opening. CheckFileInfo and the endpoints use the same result. If downloads are forbidden, Print, Copy, Export and Save As go too. Link sessions never get Rename or Save As.

`WopiUserScope` makes the session's user the acting user during a request, so versions and activity name them. Link sessions, and all sessions under per-user encryption keys, have no acting user.

### Locks

`WopiLockMapper` keeps one lock per file, using one conditional database statement per operation.

`FilesLockMirror` holds a matching Files lock while the document is open, and a LOCK is refused if somebody else holds one.

`ReleaseExpiredLocksJob` cleans up after editors that never unlock.

`SaveLock` protects the saving of an empty file, which WOPI allows without a lock.

### Saving

With its default settings, Euro-Office writes to Nextcloud only after the last person leaves: 5 to 12 seconds later (measured, 9.3.8). "All changes saved" in its window means saved on the editor server. It shows an error for a refused save only if that was a timed save during editing; a refused final save shows nothing (measured, 9.3.8).

PutFile works in this order:

1. It checks the lock, copies the body to a temporary file and refuses it if it's incomplete or doesn't fit.
2. Unless [file locking is switched off](#the-limits-that-matter-most), it waits up to 5 seconds while someone is using the file, for example downloading it (`ReaderWait`). If that isn't enough, it answers 503. Euro-Office's closing save waits up to 40 seconds more while another save of the file is being written, so that it gets its answer before a web server or proxy gives up, which nginx does after 60 seconds by default. With a very slow database it can wait that long for a download too. Only one save per file waits, plus the one Euro-Office sends on closing; any other gets 503 at once. A file that someone locked in Files gives 409 without a wait, unless it is in use as well: then the save waits first, and gets 503 if that takes too long. That 409 has an empty `X-WOPI-Lock` header, because without one Collabora takes it for a changed document (read, 26.04.4 and later; before that, it takes any 409 for one).
3. From here to the end of the write, no other save of the file runs, with the same exception. It looks up shares, path, rights, lock and free space again, because all can change while the body arrives or the save waits. A file renamed meanwhile is saved under its new name. If the file was last changed in the current second, the save first waits for the next one and then looks everything up: the versions app tells versions apart by whole seconds, and what the save replaces would no longer be shown as a version, nor download intact (measured). For an empty file it doesn't wait, as the versions app keeps no version of one.
4. It compares the time the editor last knew with the file's. If they differ, or if the file was changed after the save arrived, Collabora gets 409 with `COOLStatusCode` 1010 and asks the person. Euro-Office's save goes on to step 5, and if it is written, that is logged ([why](design.md#departures-from-wopi)).
5. Without Collabora's timestamp, what counts is when the file was changed, by another save or outside the editor:
   - before the save arrived: the save is written over the change;
   - after it arrived, while it waited or its body was copied: the save gets 409 and the change stays. The closing save is written all the same.

   This keeps an older save from replacing a newer one: Euro-Office sends the closing save without waiting for the answer to an earlier one (read, 9.3.10). The closing save contains all the earlier ones of its session, so it also brings the text of a save that got 409. It can't be told apart from a save of a session opened while it waited ([limit](#the-limits-that-matter-most)).
6. It writes in the scope of our own Files lock, so that lock doesn't block it. The save before it only becomes [a version](#versions-during-a-session) if it needs one. `EncryptionKeyLoader` works around a [server fault](#depending-on-others) with encrypted files.

### Versions during a session

If timed saves are switched on in Euro-Office, each of them would leave a version. The versions app thins those out, and the one from before the session can be gone after little more than an hour (calculated from the server's rule). So a timed save makes no version of what it replaces if all of this is true:

- The editor started from what is in the file: the save has the file's timestamp.
- That content is the last timed save of the same session, which lasts for as long as its lock does: until the UNLOCK or, if there is none, for 30 minutes after the editor last took or refreshed it. `office_wopi_locks` holds the file's Version after that save.
- The newest version before it is less than an hour older.
- It is in the version list, and nobody has given it a name.
- If the save has no acting user, the list names no author for it. The new content takes over its entry, and would otherwise go under someone else's name.

Euro-Office marks a timed save with `X-LOOL-WOPI-IsAutosave: true`. It never sends `false`, but leaves the header out (measured, 9.3.10), so a save without that mark leaves a version, such as one from the Save button.

The save on closing follows the same rule if nothing was typed since the last save: `X-LOOL-WOPI-IsModifiedByUser` is then missing, and the document is the same as before (measured, 9.3.10). A change to the file after that save arrived always gets a version. If something was typed, the save always leaves one, because Euro-Office doesn't send it again if its write breaks off. Neither counts as the session's last save: a session opened meanwhile has the same lock ID, and its first save would otherwise replace the text without a version. The same goes for a save written over a change made elsewhere, so the next one leaves one version more.

In any doubt a version is made, also if something can't be read. Collabora's saves aren't covered yet.

`SessionVersions` decides when the versions app asks, with an event of its own (`CreateVersionEvent`). By then the file is locked for the write, so no upload can get in between. That event isn't part of the server's public interface. If it stops coming, every save leaves a version again, and office logs a warning once a day.

What this doesn't do (read):

- Text that is typed, saved by the timer and deleted again within the hour is in no version. That is the price of one version an hour.
- The version from before a session can still go early if named people and link visitors take turns saving for more than an hour, or if someone also changes the file outside the editor. The versions app also thins out versions without timed saves.
- It can also go if the document stays open for more than an hour without a change and something is typed right before closing. The save on closing then leaves a version, and the versions app keeps only one an hour of those older than an hour (calculated).
- An edit about a day later can cost it too: the versions app keeps only one a day of those older than a day, and that can be one from during the session (calculated).
- In a file shared from another Nextcloud server, every save still leaves a version.
- Under per-user encryption keys, a save by the owner or by someone the file is shared with makes all earlier versions unreadable, unless the file has a share link. That is the same without this rule (measured, see [the limits](#the-limits-that-matter-most)).
- If a timed save breaks off while it is written, the newest version can be up to an hour older than the last save, and after a pause much older by the clock. The editor server still has the text, and the session's next save writes it, unless the PHP worker was killed: then [saves are refused for about an hour](#the-limits-that-matter-most). If the save on closing breaks off and has left no version, there is no next one: what was typed since the newest version can be lost.
- If the closing save of an old session reaches us late, after a newer session has saved, it can carry the newer save's time and replace it without a version. The newer session's own closing save brings the text back, unless that fails too (never seen).
- A change made on the storage itself, past Nextcloud, is replaced without a version if the file has kept its time.
- If someone names the current version at the very moment a save is written, the name can end up on the new content.
- If someone opens the version list at the very moment such a save is written, the current content can be listed without the name of who saved it.

### Save As, rename and Version

`RelativeFileCreator` handles Save As. A suggested name is repaired if necessary and gets the next free number. The copy goes beside the document or, where the person may not create files, into their own folder. A request to overwrite gets 501, and a taken exact name without that request gets 409. Save As checks rights, folder and free space again right before writing, and gives the copy a session that ends no later than the current one.

A rename to a taken name gets the next free one. `FolderLock` stops two rename or Save As requests from choosing the same name.

`FileVersion` combines modification time, size and a counter from `WriteCounts`, which `FileWrittenListener` raises on every write the server reports.

### Closing

Sessions end early when the file, share or user is deleted. `CleanupJob` removes expired tokens.

### Where editor differences live

- `EditorActionChooser`: which action to open.
- `DiscoveryService`: the shape of the editor's address, including the spelling of the WOPISrc parameter.
- `editorMessages.ts`: messages between page and editor.
- `TimedSave`: which saves Euro-Office makes by itself.
- `ClosingSave`: which save is the last one of its session.
- `CollaboraSave`: which saves come from Collabora.
- `EditWarning` and `DiscoveryService`: the file types that a save damages, one list for the question before editing and one for what Files doesn't offer.
- `WopiController`: the choice made for an outdated save, which should move out, and flags sent in both editors' spelling. Before the [conflict copy](design.md#decided-not-built) is built, the class will be split into one class per job, without changing behaviour.

Collabora downloads the file before it locks it, and renews a lock by repeating LOCK (both measured, 26.04.6). Nothing may rely on LOCK coming first.

`EditorCapabilitiesStore` stores what the editor server says it can do, but nothing uses it yet.

## The ten rules today

The numbers match [the rules](design.md#the-rules).

| Rule | Kept? | What is missing |
|---|---|---|
| 1. Rights decided in one place, on every request | Yes, with limits | The check and the write of a save are still [two steps](#saving). Some things are read once per request, so a change to them counts from the next one: a lowered quota, team folder membership and advanced permissions, a disabled account, an expired session, and server settings |
| 2. A save belongs to its session's person | Partly | Saves by link visitors, and all saves under per-user encryption keys, name nobody. When several people edit together, the save names the person whose session carried it |
| 3. A save only replaces what the session started from | Not for Euro-Office | Its save replaces a change made elsewhere before the save arrived, and its closing save also one made [while it waited](#saving). The earlier content survives only as a file version, if versions are on. For both editors, times are compared in whole seconds, so a change in the same second as the last save isn't noticed |
| 4. Nobody else writes while an editor holds the lock | Partly | It holds between editors. Other apps and sync clients are kept out only with `files_lock` installed, and [not yet everywhere](#depending-on-others) |
| 5. A save is stored, or a person is told | No | The administrator sees only the last save that office itself refused, for 24 hours, in the setup checks and `office:check`. A PutFile refused with 503 is dropped there earlier, once a save of the same file that arrived after the refusal is stored. Any other refusal stays, even if the closing save brought its text. Saves refused because of the caller's address, an unknown editor or a wrong signature are only in the log. Office doesn't tell the person who typed it. Saves lost to maintenance mode, a stopped web server or a network fault never reach office and aren't recorded |
| 6. One file has one WOPI address | Only with `callback_url` set | Without it, the address follows the hostname each person used, and a second person coming through another hostname can only read (measured, on a Euro-Office development build). Setup checks warn about several trusted domains, but don't notice http and https on one host |
| 7. Editor differences stay out of the core | Mostly | The choice made for an outdated save still sits in [`WopiController`](#where-editor-differences-live) |
| 8. Only the configured editor may call | Partly | An editor that publishes no keys [is accepted](design.md#other-decisions). Then only the token is checked, plus the caller's address if a list is set |
| 9. Restrictions are enforced on the server | Partly | Hiding print, copy or export can [only be asked of the editor](design.md#what-we-trust-the-editor-with), because it needs the file's content to show it |
| 10. The overview always runs, one connector is active | Partly | Office doesn't edit while another connector is enabled. But editing also depends on a [stored switch](#is-editing-on), so a server can end up with no active connector |

## The limits that matter most

These come on top of the gaps in the table above, and the list isn't complete.

- After a refused Euro-Office save, the editor server keeps the edit and offers it at the next opening. Closing that session writes it over anything newer (measured, 9.3.8).
- A save gets 503 if someone is still downloading the file after 5 seconds, or if another save of it takes too long to be written. Collabora tries again (read, 26.04.6), and so does the development version of Euro-Office with the closing save, up to three times (measured). Euro-Office 9.3.10 doesn't: it keeps the edit, as after any refused save (measured).
- If a file is still locked in Files when the document is closed, Collabora gives up after five failed attempts, and the edit is lost unless its quarantine is on (read, 26.04).
- If a save takes longer than the web server or a proxy waits for an answer, Euro-Office counts it as failed (read, 9.3.10), although office may still store it. The 40 seconds of the closing save leave room for a normal write, not for a very slow one.
- An earlier Euro-Office save could still replace the closing one if it reached office only after that was stored and before the editor server gave up its lock. The editor server sends no other save once the last person has left (read, 9.3.10), so such a save would have to be overtaken on its way. Not seen, and not ruled out.
- If someone reopens a document in Euro-Office while its closing save still waits, text can end up only in a file version or on the editor server. All sessions of a file use the same lock ID, so office can't tell them apart: the waiting save can replace a newer one, a save of the new session can replace the waiting one, and whichever session closes first takes the lock away, so that the other's saves get 409 (measured, 9.3.10, for a new session's saves; run against office without the editor for a waiting one).
  - If no timed save was stored before, Euro-Office says that the version has changed, reloads, and opens the document once the closing save is stored. Nothing is lost (measured once, 9.3.10).
  - If one was, the document opens at once and can be edited, without what the waiting save brings. That text is then only in a version. The new session's text stays on the editor server, which offers it at the next opening (measured once, 9.3.10).
- What a save replaces can still share a second with it, and is then lost as a version: if the file's time is one second ahead, as with servers whose clocks differ; if an upload brought its own time to an external storage that refuses to set it (SMB, FTP or S3; read); or if an upload ends between the last lookup and the write, which can always happen (not seen).
- If a PHP worker is killed during a save, for example by a `request_terminate_timeout` below 50 seconds, the locks that save held stay for about an hour. If it was still waiting for the file, other closing saves of the file, or other ordinary ones if it was one of those, get 503 at once while the file is in use, and are stored when it is free. If it was already being written, or waiting for the next second before that, every save of the file gets 503 until then, even when nobody uses it.
  - If it was already being written, the file can also stay cut off for that long, and after a timed save the newest version can be up to an hour older than what was there. The save on closing is refused too, and Euro-Office 9.3.10 doesn't send it again but keeps the edit on the editor server (read, not run).
- If file locking is switched off in Nextcloud (`filelocking.enabled`, on by default), saves of a file no longer keep each other out, unless it is empty and not locked, and none waits for a download or another save (run for a save during another one). Of two saves at the same time the older one can then finish last, and the text of the newer one can be missing from the versions too (read). Renames and Save As don't keep each other out either, so one can write over a file that has just taken the name (read).
- Saves are refused once the session has expired ([planned change](design.md#decided-not-built)).
- The editor page doesn't notice when Nextcloud can't be reached ([planned change](design.md#decided-not-built)).
- After the editor's address changes, open documents can't be saved until discovery has been read from the new address. If a different editor with its own keys answers there, saves from the previous one stay refused.
- Under per-user encryption keys, a save by the owner or by someone the file is shared with makes all earlier versions unreadable, and a later upload doesn't bring them back (measured). If the file has a share link, they stay readable. With or without a link, a save by someone the file is shared with leaves no version of what it replaces. The setup checks warn about it ([why it's allowed](design.md#other-decisions)).
- Writes the server doesn't report, such as those made directly on the storage, change Version only through time or size. Euro-Office's viewers ignore Version anyway (read).
- OpenDocument files open for editing in Euro-Office ([planned change](design.md#decided-not-built)).
- Restoring a version while the document is open fails, because the versions app allows it only for apps it names (tried once).
- Federated shares are untested.
- Some types are offered for editing although a save damages them (measured with an Excel macro project in the test files):
  - Euro-Office 9.3.10 saves `dotm`, `potm`, `ppsm` and `xltm` as another type under the same name, a document, presentation or workbook, and keeps the macros. It removes the macros from `xlsb`.
  - Collabora Online 26.04.6 saves `dotm`, `potm` and `xltm` as plain templates without their macros. It also drops a macro's keyboard shortcut from `xlsm` and turns `007` into `7` in `tsv`. `xlsb` opened only for viewing. A `slk` file in Windows-1252 loses its non-ASCII letters (a UTF-8 one keeps them), and `dbf` loses the code-page byte in its header. An `odm` file didn't finish loading. Tests with `dif` were inconclusive.
  - Opening [asks first](#opening) for `dbf`, `dotm`, `epub`, `fb2`, `html`, `potm`, `ppsm`, `slk`, `xlsb` and `xltm`, but not for `xlsm`, `tsv`, `dif` or `odm`.
- A save in Euro-Office 9.3.10 also loses parts of the files below (measured with one test file per type, one edit and one save; only some features were looked for). Of these types, opening [asks first](#opening) only for `epub`, `fb2` and `html`. An `ots` file lost nothing that was looked for.
  - `csv`: `007` becomes `7`, `12345678901234567890` becomes `9.2233720368547758e+18` and `=1+1` becomes `2`. A byte order mark is added.
  - `txt`: an indented line loses its leading tab. A byte order mark is added, LF becomes CRLF and the final line end is dropped.
  - `rtf`: the comment.
  - `html`: the title, author, HTML comment, border, the image's alternative text and the spaces between differently formatted words.
  - `epub`: the picture, the border, the publisher and the spaces between differently formatted words. The table of contents is replaced by a single entry.
  - `fb2`: the book title, author and annotation. The epigraph, poem and citation keep their text but not their structure. Files doesn't offer `fb2`; opening its direct address asks first.
  - `ott`: the heading becomes a plain paragraph, and the comment is lost.
  - `otp`: the slide transition.

### Depending on others

| What | Where |
|---|---|
| Files locks are ignored in some received shares, team folders and external storage | [files_lock#1551](https://github.com/nextcloud/files_lock/pull/1551) |
| Files locks stay behind if office is disabled in maintenance mode; `occ files:lock --unlock` removes them | [files_lock#1571](https://github.com/nextcloud/files_lock/issues/1571) |
| Encrypted files on object storage can't be overwritten without our workaround | [server#68546](https://github.com/nextcloud/server/issues/68546) |
| External S3 reports failed saves as stored (measured, Nextcloud 35.0.4) | [server#67423](https://github.com/nextcloud/server/issues/67423) |
| External SMB did the same, and left cut-off files (measured, Nextcloud 35.0.4) | Nextcloud server |
| Automatic logout can't see activity inside Euro-Office | [web-apps#582](https://github.com/Euro-Office/web-apps/issues/582) |

SFTP and team folders weren't part of the storage measurements.

## How we prove it

| Layer | Shows | Can't show |
|---|---|---|
| PHP unit tests | One class's decisions, on every supported PHP version | Whether the server behaves like the stand-in |
| Integration tests | Real requests to a real Nextcloud on SQLite, MySQL, PostgreSQL and Oracle, with `files_lock` | What an editor does: the editor is a stub |
| Encryption job | A few save tests with per-user keys, SQLite only | Files locks, other databases, object storage |
| Microsoft's WOPI validator | Signed protocol requests, step by step | Anything office doesn't announce: those groups are skipped |
| Vitest | Page logic and messages | A real editor frame |
| Browser tests | Open, edit and save with real Euro-Office 9.3.10 and Collabora | What is listed below |

53 validator cases must pass. `tests/validator/known-failures.txt` lists seven accepted failures: four for the extension in rename, two for overwriting by Save As, one for 401 after a deletion ([why](design.md#departures-from-wopi)). CI also fails when a listed case starts to pass.

No browser test covers two people editing together, a guest saving, a crash, an outside change with Euro-Office, the clipboard, Files locks, or moving between connectors. External storage and team folders aren't tested in CI at all.

Three habits, learnt from mistakes:

- A test counts once it has been seen to fail for the right reason.
- A claim about an editor names the version it was run on, or says it was only read.
- Tests of shared files use different people for owner, recipient and editor, with different paths.
