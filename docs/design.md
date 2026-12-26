# Editing documents through WOPI: design

Read this before you propose or review a change. Agree a change to a rule or decision first, and make it apart from code changes. [how-it-works.md](how-it-works.md) describes today's code and the rules it doesn't keep yet.

For statements about editors, **measured** means seen with a real editor of the version named, and **read** means found in its source and never run.

## What the app is

Nextcloud Office (`office`) has an overview page and is a **WOPI host**: it lets an editor server open and save files in Nextcloud, which is the part this document covers. It isn't an editor, and it doesn't add WOPI to other apps: richdocuments and eurooffice-nextcloud are separate connectors. Euro-Office comes first, but Collabora also opens and saves, and nothing we build may break it.

## Terms

| Term | Meaning |
|---|---|
| WOPI | Microsoft's protocol between a file host and an editor |
| Connector | An app that lets an editor open Nextcloud files. The *old connector* is eurooffice-nextcloud |
| Discovery | The editor's list of file types, addresses and public keys |
| WOPISrc | The address of one file on the host, which the editor calls |
| Session | One person having one file open, identified by an access token |
| CheckFileInfo, GetFile, PutFile, PutRelativeFile, RenameFile | The operations: ask about the file and rights, download, save, Save As, rename |
| Version | A value the host sends for each state of the file's content |
| Proof keys | The keys behind the editor's signature on each request |
| Files lock | The lock people see in Files, from the separate `files_lock` app |

## The rules

Every change must keep these. [The table of what is kept today](how-it-works.md#the-ten-rules-today) uses the same numbers.

1. **Rights are decided in one place, again on every request.** Otherwise the editor shows a button that the server refuses, or a withdrawn share keeps working.
2. **A save belongs to the person whose session it is.** Versions and activity must name the right person, and a link visitor must never appear as the owner.
3. **A save only replaces the content the session started from.** Otherwise somebody's work disappears.
4. **While an editor holds the lock, nobody else writes.** Otherwise another app or a sync client changes the file under the people editing it.
5. **A save is stored, or a person is told.** Otherwise people close a document believing their work is safe.
6. **One file has one WOPI address.** Editors recognise "the same document" by its address, so two addresses mean two separate sessions.
7. **Differences between editors stay out of the core.** They live in a few named places, so that a second editor doesn't need a rebuild.
8. **Only the configured editor may call.** The opener's browser holds the access token, so the token alone doesn't show who is calling.
9. **Nextcloud's restrictions are enforced on the server.** An editor's interface isn't a protection. Where only the editor can apply a restriction, we say so.
10. **The overview always runs, and exactly one connector is active.** With two, both would open the same files; with none, nobody can edit.

## What we trust the editor with

The editor server reads every opened document in full, and its saves are written with the session person's rights, so run and update it as carefully as Nextcloud itself.

We trust it with nothing else: a token expires, and opens one file for one person with no more than their current rights. Nextcloud checks whether someone may write, rename or save a copy, whatever the editor shows or sends. The exception is hiding print, copy and export: only the editor can do that, so those settings discourage people but don't protect content.

## Departures from WOPI

These are on purpose.

- **Rename answers with the extension,** although WOPI wants the name without it, because Euro-Office otherwise shows everybody a title without extension until they reload (measured, 9.3.8). Collabora also expects the extension (read).
- **An outdated Euro-Office save is written** until the [conflict copy](#decided-not-built) replaces this, if the change was made before the save arrived. If the file changes after that, only the closing save is still written; any other gets 409, because the closing save brings its text again. WOPI has no rule for this. Euro-Office doesn't act on the answer Collabora understands (read), and neither retries a refused final save nor tells the person (measured, 9.3.8), so refusing would hide the edit on the editor server.
- **A 409 for a changed document has no `X-WOPI-Lock`,** although WOPI asks for it on every 409, because Collabora takes a 409 with that header for a lock (read, 26.04.4 and later).
- **User ids are sent as they are,** although WOPI allows only letters and digits, because Nextcloud ids can contain other characters.
- **No size limit unless the editor sends one.** WOPI assumes 2 GB, but Collabora sends no limit (read), so it would lose larger files that open today.
- **Save As never overwrites** and answers 501 when asked to. Neither editor asks (read).
- **Some suggested names still get 400,** although WOPI says never: undecodable names, paths, empty names, names Nextcloud refuses even after repair, and file types that aren't allowed.
- **DeleteFile isn't offered.** It's optional, and people delete in Files.
- **A deleted file gets 401, not 404,** because deleting it ends its sessions, so the token is unknown.

## Other decisions

- **Tokens are stored as hashes,** so a copy of the database opens nothing.
- **Rights are live, below a ceiling fixed at opening.** Live rights alone could turn a read-only session into a writing one, and stored rights alone would survive a withdrawn share.
- **Files shows the lock,** because WOPI asks that no other application can write, and only `files_lock` can stop them.
- **Not every Euro-Office save leaves a version.** During a session it's usually at most one an hour, because the versions app would otherwise thin out the one from before the session. When named people and share-link visitors take turns, there can be more, so that no version carries the wrong name. The save on closing leaves one too, unless nothing was typed since the last save. Collabora's saves aren't covered yet.
- **Per-user encryption keys give a warning, not a refusal.** Saving works, at [a cost to earlier versions](how-it-works.md#the-limits-that-matter-most).
- **The app goes live only when it does everything the old connector does,** with exceptions decided one by one; odd behaviour of the old connector is questioned, not copied. The first exception: managing the editor's fonts from Nextcloud. The administrator adds them on the editor server.
- **An editor without proof keys is accepted, with a warning,** because not every installation has them. If an editor stops publishing its keys at the same address, an administrator has to accept that first.
- **One active editor for now.** Before the first release, sessions, locks, proof keys and stored editor details will each record which server they belong to, with one server as the default. Choosing between several comes later ([#224](https://github.com/nextcloud/office/issues/224)).
- **No backup in the browser, for now.** We don't try to recover edits lost in a browser crash.
- **Before someone who can write opens a file of certain types that saving can damage, a page asks whether to open it read-only.** It asks at every opening unless the address already carries an answer, and no answer gives anyone more rights than they had.

## Decided, not built

- **Conflict copy, for Euro-Office only.** If the file has changed since Euro-Office last received it, the save goes to a copy such as `report (conflicted copy 2026-12-22 143000).docx`, beside the original or in the person's own folder, and that person is told. A link visitor who may not create files gets a refusal.
- **Sessions of 24 hours by default, configurable,** because Euro-Office can't renew a token (read, 9.3.8). Collabora can, so its token is replaced within the session, only when the person's own browser asks.
- **OpenDocument files open read-only in Euro-Office,** because editing them in place lost content in a trial, and "Convert to edit" makes a new file. An administrator will be able to allow direct editing, with a warning; Collabora isn't affected.
- **A warning when Nextcloud can't be reached.** A person with a document open is told and advised to download a copy, because their work may never reach Nextcloud.

## Tried and dropped

Check here before proposing one of these again.

- **The etag, or time and size, as Version:** equal-size saves within a second change neither, and Files locks change the etag. Hence Version also includes a counter.
- **Nextcloud's file metadata for that counter:** if another app stores metadata at the same moment, one value silently disappears (measured on SQLite and PostgreSQL).
- **Comparing inside the server's write hooks:** the server skips them for files outside the first user's folder set up in a request and swallows their exceptions, so a missed check goes unnoticed.
- **The conflict copy for Collabora too:** Collabora marks a chosen "overwrite" only by leaving out the timestamp, so our check would refuse it.
- **Looking up a lock, then writing it:** two requests both got the lock in 239 of 300 rounds ([#258](https://github.com/nextcloud/office/pull/258)).
- **A memory cache or Nextcloud's own file locks for WOPI locks:** a cache can lose entries, file locking can be switched off, and GET_LOCK needs a stored lock.
- **Creating an empty file, then filling it:** where someone may create but not change files, the second step fails and an empty file stays behind.
- **Remembering Save As requests to prevent duplicates:** built and reverted ([#310](https://github.com/nextcloud/office/pull/310)), so two identical requests make two files.
- **Fetching discovery while pages render:** a slow editor server slowed Files down ([#253](https://github.com/nextcloud/office/pull/253)).
- **Naming the editor's address in the frame's clipboard permission:** keyboard copy and paste already work (tested by hand in Chrome, Safari and Firefox, Euro-Office nightly 9.4.0 build 37), and naming the address added a way to lose text when cutting.
- **`CopyPasteRestrictions: CurrentDocumentOnly`:** it blocked copying within the document too, like `BlockAll` (measured with Euro-Office, version not recorded).
- **Announcing a feature without its handler:** "insert image" did nothing ([#268](https://github.com/nextcloud/office/pull/268)).
- **Making a logged-in link visitor the acting user:** the versions app then looks for the file in that person's folders and logs an error.
- **Renewing a token by opening the file again:** it would repeat the link and password logic and recompute the ceiling.
- **Detecting failed saves on external storage by comparing times:** it raises false alarms, and the fault is in the server.
- **Turning editing on automatically after an upgrade:** an administrator must decide that, and a command does it.
