<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Controller;

use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Exception\FreeNameNotAllowedException;
use OCA\Office\Exception\RelativeTargetExistsException;
use OCA\Office\Exception\WopiRequestRefused;
use OCA\Office\Http\ClosingSave;
use OCA\Office\Http\SpooledBody;
use OCA\Office\Http\TimedSave;
use OCA\Office\Middleware\Attribute\WopiEndpoint;
use OCA\Office\Middleware\Attribute\WopiOverrideEndpoint;
use OCA\Office\Service\EncryptionKeyLoader;
use OCA\Office\Service\ErrorKind;
use OCA\Office\Service\FilesLockMirror;
use OCA\Office\Service\FileVersion;
use OCA\Office\Service\FolderLock;
use OCA\Office\Service\FreeName;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\ReaderWait;
use OCA\Office\Service\RelativeFileCreator;
use OCA\Office\Service\SaveLock;
use OCA\Office\Service\SessionVersions;
use OCA\Office\Service\WopiFileLocation;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiFileName;
use OCA\Office\Wopi\WopiOverride;
use OCA\Office\Wopi\WopiRequestContext;
use OCA\Office\Wopi\WopiRight;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\NoLockProviderException;
use OCP\Files\Lock\OwnerLockedException;
use OCP\Files\Node;
use OCP\Files\NotEnoughSpaceException;
use OCP\Files\NotPermittedException;
use OCP\Files\StorageNotAvailableException;
use OCP\IRequest;
use OCP\ITempManager;
use OCP\Lock\LockedException;
use OCP\PreConditionNotMetException;
use Psr\Log\LoggerInterface;

class WopiController extends Controller {
	private const int COOL_STATUS_DOC_CHANGED = 1010;
	// PostMessageOrigin for a session without an origin: a URL, so an editor's postMessage to it doesn't throw, whose origin is opaque and matches no page.
	private const string NO_ORIGIN = 'about:invalid';
	/** Both editors give up on a rename after 30 s: refuse well before that, or it happens after they said it failed. */
	private const int RENAME_WAIT_SECONDS = 10;

	private ?WopiRequestContext $context = null;

	public function __construct(
		string $appName,
		IRequest $request,
		private WopiLockMapper $wopiLockMapper,
		private ILockManager $lockManager,
		private LoggerInterface $logger,
		private IFilenameValidator $filenameValidator,
		private WopiSessionAccess $sessionAccess,
		private ITempManager $tempManager,
		private LogThrottle $logThrottle,
		private WopiFileLocation $fileLocation,
		private RelativeFileCreator $relativeFiles,
		private EncryptionKeyLoader $encryptionKeyLoader,
		private FolderLock $folderLock,
		private FilesLockMirror $filesLock,
		private FileVersion $fileVersion,
		private SaveLock $saveLock,
		private ReaderWait $readerWait,
		private SessionVersions $sessionVersions,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Set by WopiGateMiddleware once the request has passed it.
	 */
	public function setRequestContext(WopiRequestContext $context): void {
		$this->context = $context;
	}

	private function context(): WopiRequestContext {
		return $this->context ?? throw new \LogicException('WOPI request reached the controller without passing the gate');
	}

	/**
	 * WOPI CheckFileInfo — returns metadata about the file.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: 'wopi/files/{fileId}')]
	#[WopiEndpoint(WopiRight::Read, reports: [WopiRight::Write, WopiRight::Rename, WopiRight::Print, WopiRight::Copy, WopiRight::Export, WopiRight::WriteRelative])]
	public function checkFileInfo(): JSONResponse {
		// Every right-shaped key comes from the rights the endpoints check. A Files lock that stops
		// the editor's saves (another user's, or another app's) is the one thing on top: it takes
		// UserCanWrite away, by the same rule as LOCK (FilesLockMirror::stopsSaves), so the editor
		// opens read-only rather than failing every save on that lock.
		$context = $this->context();
		$rights = $context->rights;
		$wopi = $context->token;
		$file = $context->file;

		$isAnonymous = $wopi->isAnonymous();
		$isShareSession = $wopi->isShareSession();
		$displayName = $isAnonymous
			? ($wopi->getGuestDisplayname() ?? 'Guest')
			: ($context->editor?->getDisplayName() ?? $wopi->getEditorUid() ?? '');

		$canWrite = $rights->has(WopiRight::Write);

		try {
			$locks = $this->lockManager->getLocks($wopi->getFileid());
			foreach ($locks as $lock) {
				if ($this->filesLock->stopsSavesNow($lock)) {
					$canWrite = false;
					break;
				}
			}
		} catch (NoLockProviderException|PreConditionNotMetException) {
		}

		$canExport = $rights->has(WopiRight::Export);
		$canPrint = $rights->has(WopiRight::Print);
		$canCopy = $rights->has(WopiRight::Copy);

		return new JSONResponse([
			'BaseFileName' => $file->getName(),
			'Size' => $file->getSize(),
			'Version' => $this->fileVersion->of($file),
			'UserId' => $isAnonymous ? 'Guest-' . substr(md5($wopi->getTokenHash()), 0, 8) : $wopi->getEditorUid(),
			'OwnerId' => $wopi->getOwnerUid(),
			'UserFriendlyName' => $displayName,
			'IsAnonymousUser' => $isAnonymous,
			'UserCanWrite' => $canWrite,
			// Euro-Office offers Save As when this is false; it doesn't check it before sending PutRelativeFile.
			'UserCanNotWriteRelative' => !$rights->has(WopiRight::WriteRelative),
			'PostMessageOrigin' => $this->postMessageOrigin($wopi),
			'LastModifiedTime' => $this->toISO8601($file->getMTime()),
			'SupportsUpdate' => true,
			// WOPI locks live in office_wopi_locks, not in an NC lock provider, and PutFile requires one
			// on non-empty files: clients only send LOCK when this is true, so it must not depend on files_lock.
			'SupportsLocks' => true,
			'SupportsGetLock' => true,
			'SupportsExtendedLockLength' => true,
			// The host supports renaming; whether this session may is UserCanRename.
			'SupportsRename' => true,
			'UserCanRename' => $rights->has(WopiRight::Rename),
			'HideExportOption' => !$canExport,
			'DisableExport' => !$canExport,
			'DisablePrint' => !$canPrint,
			'HidePrintOption' => !$canPrint,
			'DisableCopy' => !$canCopy,
			// Copying the document out would hand over the content the session withholds; the value
			// is only defined as a restriction, so it is left out when there is none.
			...($canCopy ? [] : ['CopyPasteRestrictions' => 'BlockAll']),
			'HideUserList' => '',
			'EnableOwnerTermination' => $canWrite && !$isShareSession,
			'HasContentRange' => true,
			'FileNameMaxLength' => self::nameMaxLength($file->getName()),
			...$this->fileLocation->breadcrumb($wopi, $file),
			// ServerPrivateInfo is intentionally empty — credentials must never travel via CheckFileInfo.
			'ServerPrivateInfo' => [],
		]);
	}

	/**
	 * WOPI GetFile — returns the binary content of the file.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'GET', url: 'wopi/files/{fileId}/contents')]
	#[WopiEndpoint(WopiRight::Read)]
	public function getFile(): Http\Response {
		try {
			return $this->fileContents($this->context()->file);
		} catch (StorageNotAvailableException $e) {
			throw WopiRequestRefused::unavailable('Storage not available', $e);
		}
	}

	/** $file's bytes, or the range the request asks for. */
	private function fileContents(File $file): Http\Response {
		if ($this->exceedsExpectedSize($file)) {
			return new JSONResponse(['message' => 'The file is larger than the editor expects'], Http::STATUS_PRECONDITION_FAILED);
		}

		if ($file->getSize() === 0) {
			$empty = new Http\Response();
			$empty->addHeader('Content-Type', 'application/octet-stream');
			return $empty;
		}

		$rangeHeader = $this->request->getHeader('Range');
		if ($rangeHeader !== '') {
			return $this->getFileRange($file, $rangeHeader);
		}

		$resource = $file->fopen('rb');
		if ($resource === false) {
			return new JSONResponse(['message' => 'Could not open file for reading'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
		$response = new StreamResponse($resource);
		$response->addHeader('Content-Type', 'application/octet-stream');
		return $response;
	}

	/**
	 * Whether $file is larger than the editor's X-WOPI-MaxExpectedSize. MS-WOPI bounds "the expected
	 * size of the file being requested" and says nothing of Range, so the whole file is compared for
	 * a Range request too.
	 *
	 * Without the header there is no check: MS-WOPI's 2 GiB default for a missing one would refuse
	 * large files to editors that don't send it. The value must be digits only, as putFile reads
	 * Content-Length, leading zeros counting as the number they spell; where putFile answers 400,
	 * anything else here, a number past the largest integer included, is ignored. A repeated header
	 * arrives joined ("100, 100") and is ignored too. A size the file cache doesn't know (-1), or a
	 * stale one, fails open: the editor enforces its own limit on what it receives.
	 */
	private function exceedsExpectedSize(File $file): bool {
		$header = $this->request->getHeader('X-WOPI-MaxExpectedSize');
		if (!ctype_digit($header)) {
			return false;
		}
		$expected = (int)$header;
		// Just past the largest integer the cast saturates; far past it, it gives 0, which would refuse
		// every file. A number the cast doesn't spell back is ignored.
		if ((string)$expected !== (ltrim($header, '0') ?: '0')) {
			return false;
		}
		return $file->getSize() > $expected;
	}

	/**
	 * WOPI PutFile — saves binary content sent by the editor.
	 *
	 * Nextcloud's advisory locking is acquired around the write so other
	 * processes see a consistent file.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'POST', url: 'wopi/files/{fileId}/contents')]
	#[WopiEndpoint(WopiRight::Write)]
	public function putFile(
		int $fileId,
	): JSONResponse {
		$file = $this->context()->file;

		// A save without the lock is refused before its body is copied, and the lock is checked
		// again before the write. PHP usually has the whole body before the script starts, so
		// refusing here saves the local copy, not the upload.
		$refusal = $this->lockRefusal($fileId, $file);
		if ($refusal !== null) {
			return $refusal;
		}

		try {
			$versionOnArrival = $this->versionOrNull($file);
			$timeOnArrival = $file->getMTime();
			$spooled = $this->receiveBody('PutFile', $fileId, self::freeSpaceAt($file));
			if ($spooled instanceof JSONResponse) {
				return $spooled;
			}

			try {
				// The wait comes before the checks: they must see the file as it is afterwards.
				$saved = $this->readerWait->whenWritable($file, ClosingSave::is($this->request), $this->fileStillWritable(...), fn (): File|JSONResponse => $this->checkAndWrite($fileId, $file, $spooled, $versionOnArrival, $timeOnArrival));
				if ($saved instanceof JSONResponse) {
					return $saved;
				}
				$file = $saved;
			} finally {
				$spooled->discard();
			}
		} catch (WopiRequestRefused $e) {
			// The gate answers it, from its status table.
			throw $e;
		} catch (LockedException $e) {
			// Someone locked it in Files. A file that is only in use gets 503, from ReaderWait.
			$context = ['fileId' => $fileId, 'error' => ErrorKind::of($e)];
			// Collabora sends the save again every few seconds for as long as the lock is there (read).
			if ($this->logThrottle->allows('wopi-save-locked-in-files-' . $fileId, 86400)) {
				$this->logger->warning('Rejected save of file {fileId}: locked in Files by another user or app (repeats within a day are logged at debug level)', $context);
			} else {
				$this->logger->debug('Rejected save of file {fileId}: locked in Files by another user or app', $context);
			}
			// The header is empty because that lock has no WOPI ID. Without the header, Collabora takes a 409
			// for a document that was changed (read, 26.04.4 and later; before that, any 409).
			return $this->lockConflict('', 'File is locked');
		} catch (StorageNotAvailableException $e) {
			throw WopiRequestRefused::unavailable('Storage not available', $e);
		} catch (\Throwable $e) {
			$this->logger->error('PutFile for file {fileId} failed', ['fileId' => $fileId, 'exception' => $e]);
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$response = new JSONResponse(['LastModifiedTime' => $this->toISO8601($file->getMTime())]);
		// Read once the write has let go of the file: a write by someone else just after it can be counted
		// in here, unless the lock provider keeps the file locked until the request ends (the database one does).
		$version = $this->versionOrNull($file);
		if ($version !== null) {
			$response->addHeader('X-WOPI-ItemVersion', $version);
		}
		return $response;
	}

	/**
	 * The last checks of a PutFile and its write.
	 *
	 * @param ?string $versionOnArrival what versionOrNull() gave when the save arrived
	 * @param int $timeOnArrival the file's modification time then
	 * @return File|JSONResponse the file as written, or the answer refusing the save
	 * @throws WopiRequestRefused
	 * @throws LockedException
	 */
	private function checkAndWrite(int $fileId, File $file, SpooledBody $spooled, ?string $versionOnArrival, int $timeOnArrival): File|JSONResponse {
		$saveLock = null;
		try {
			// Before the file is looked up again, so that what is found can't change until the write.
			$saveLock = $file->getSize() > 0 ? null : $this->saveLock->take($fileId);

			// Everything that decides whether this save may land is checked again just before the
			// write: another session can lock or change the file, or the right to write can go,
			// while the body is copied. Where PHP streams the body to the script (one larger than
			// post_max_size behind a front end that doesn't buffer it), that is the whole upload.
			$file = $this->fileStillWritable();
			// The versions app keeps no version of an empty file, so there is none to protect.
			if ($file->getSize() > 0 && $this->readerWait->untilItsSecondIsOver($file)) {
				// Only other saves were kept out during that second.
				$file = $this->fileStillWritable();
			}

			$refusal = $this->writeRefusal($fileId, $file, $saveLock !== null);
			if ($refusal !== null) {
				return $refusal;
			}

			// Other files can have taken the room since the body arrived. The write would then stop at the
			// quota and leave a document cut short.
			if (!self::fits($spooled, $file)) {
				return self::notEnoughStorage();
			}

			// Editors echo back the LastModifiedTime from CheckFileInfo or the previous PutFile; a mismatch means
			// the file changed outside this editing session. Collabora (X-COOL-WOPI-Timestamp) answers
			// COOLStatusCode 1010 with a "document changed" prompt, as with richdocuments. Euro-Office
			// (X-LOOL-WOPI-Timestamp) has no handling for it and only refreshes its timestamp from a successful
			// PutFile, so a 409 would fail every later save of the session: write anyway, the previous content
			// stays in the file's versions, and log the overwrite. The timestamp has whole seconds, so for
			// Collabora a change since this save arrived counts too.
			$coolTimestamp = $this->request->getHeader('X-COOL-WOPI-Timestamp');
			$loolTimestamp = $this->request->getHeader('X-LOOL-WOPI-Timestamp');
			if ($coolTimestamp !== '' && (!$this->isCurrentTimestamp($coolTimestamp, $file) || $this->changedSince($versionOnArrival, $timeOnArrival, $file))) {
				$this->logger->info('Rejected save of file {fileId}: changed outside the editing session', ['fileId' => $fileId]);
				return new JSONResponse(['COOLStatusCode' => self::COOL_STATUS_DOC_CHANGED], Http::STATUS_CONFLICT);
			}
			// What changed the file since this save arrived can be a newer save of the same session, which
			// must stay: Euro-Office sends the save on closing without waiting for the answer to an
			// earlier one (read). That one is written in any case: it contains all the earlier ones of its
			// session, and none comes after it there. A session opened since then has the same lock ID, so
			// a newer save of that one can't be told apart here. Compared by Version, as times are in whole
			// seconds. No X-WOPI-Lock, because this is a changed document and not a lock: Collabora leaves its
			// timestamp out once the person has chosen to overwrite, and has to ask them again here (read).
			if ($coolTimestamp === '' && !ClosingSave::is($this->request) && $this->changedSince($versionOnArrival, $timeOnArrival, $file)) {
				$this->logger->info('Rejected save of file {fileId}: changed after the save arrived', ['fileId' => $fileId]);
				return new JSONResponse(['message' => 'File changed'], Http::STATUS_CONFLICT);
			}
			if ($coolTimestamp === '' && $loolTimestamp !== '' && !$this->isCurrentTimestamp($loolTimestamp, $file)) {
				$message = $this->sessionVersions->isLastTimedSave($file, $this->request->getHeader('X-WOPI-Lock'))
					? 'Save of file {fileId} replaces another save from the editor that it did not know about'
					: 'Save of file {fileId} overwrites a change made outside the editing session';
				$this->logger->warning($message, [
					'fileId' => $fileId,
					'editorTimestamp' => $loolTimestamp,
					'fileTimestamp' => $this->toISO8601($file->getMTime()),
				]);
			}

			$body = $spooled->stream;
			// The second try of a save writes the whole body too.
			rewind($body);
			$write = function () use ($file, $body): void {
				$this->writeWithLock($file, function () use ($file, $body): void {
					$this->encryptionKeyLoader->beforeOverwrite($file);
					$file->putContent($body);
				});
			};
			// With any other timestamp, the editor didn't start from what is in the file now.
			$isCurrent = $loolTimestamp !== '' && $this->isCurrentTimestamp($loolTimestamp, $file);
			$isTimed = TimedSave::is($this->request);
			// Unlike a timed save, a closing one isn't refused above if the file changed since it arrived.
			$isUnchanged = ClosingSave::isUnchanged($this->request) && !$this->changedSince($versionOnArrival, $timeOnArrival, $file);
			// A document is never empty, so an empty body is no ordinary save.
			if ($saveLock === null && $spooled->size > 0 && $isCurrent && ($isTimed || $isUnchanged)) {
				$this->sessionVersions->write($file, $this->request->getHeader('X-WOPI-Lock'), $write, isLast: !$isTimed);
			} else {
				$write();
			}
			return $file;
		} finally {
			if ($saveLock !== null) {
				$this->saveLock->release($fileId, $saveLock);
			}
		}
	}

	/**
	 * The bytes that can still be written at $node, or null where that is unknown or unlimited.
	 *
	 * free_space() answers a negative number for those, and false on error. A float beyond the largest
	 * integer would cast to garbage: treated as unlimited.
	 */
	private static function freeSpaceAt(Node $node): ?int {
		$freeSpace = $node->getStorage()->free_space($node->getInternalPath());
		return $freeSpace !== false && $freeSpace >= 0 && $freeSpace < PHP_INT_MAX ? (int)$freeSpace : null;
	}

	/** A save isn't refused because writes couldn't be counted, now or when it arrived: the time then has to do. */
	private function changedSince(?string $version, int $time, File $file): bool {
		$now = $version === null ? null : $this->versionOrNull($file);
		return $now === null ? $file->getMTime() !== $time : $now !== $version;
	}

	/** null if it can't be worked out, which is logged and must not fail the save. */
	private function versionOrNull(File $file): ?string {
		try {
			return $this->fileVersion->of($file);
		} catch (\Throwable $e) {
			$context = ['fileId' => $file->getId(), 'exception' => $e];
			// One key for all files: a table that can't be read fails for each of them.
			if ($this->logThrottle->allows('version-during-save-failed', 3600)) {
				$this->logger->error('Could not work out the version of file {fileId} during a save (repeats within an hour, for any file, are logged at debug level)', $context);
			} else {
				$this->logger->debug('Could not work out the version of file {fileId} during a save', $context);
			}
			return null;
		}
	}

	private static function fits(SpooledBody $spooled, Node $node): bool {
		$room = self::freeSpaceAt($node);
		return $room === null || $spooled->size <= $room;
	}

	private static function notEnoughStorage(): JSONResponse {
		return new JSONResponse(['message' => 'Not enough storage'], Http::STATUS_INSUFFICIENT_STORAGE);
	}

	/**
	 * The request body, copied to a temporary file once it has arrived whole and fits $room, or the
	 * answer refusing it. The caller discards the copy.
	 *
	 * @param string $operation the WOPI operation, for messages
	 * @param ?int $room freeSpaceAt() where the body will be written
	 * @throws \RuntimeException if the temporary copy can't be made
	 */
	private function receiveBody(string $operation, int $fileId, ?int $room): SpooledBody|JSONResponse {
		$content = $this->openRequestBody();
		if ($content === false) {
			// putContent(false) would store an empty file in place of the document.
			$this->logger->error('Could not read the {operation} request body for file {fileId}', ['operation' => $operation, 'fileId' => $fileId]);
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		$spoolPath = false;
		try {
			$header = $this->request->getHeader('Content-Length');
			// Digits only: cast to an integer, 'abc' would read as a declared empty save.
			if ($header !== '' && !ctype_digit($header)) {
				return new JSONResponse(['message' => 'Invalid Content-Length'], Http::STATUS_BAD_REQUEST);
			}
			$declared = $header === '' ? null : (int)$header;
			if ($declared !== null && $room !== null && $declared > $room) {
				return self::notEnoughStorage();
			}

			// The body is copied to a temporary file and written only once it is complete, as DAV
			// does with its part files: a body cut short or too large never reaches the document.
			// The copy costs one temporary file the size of the body on every save.
			$spoolPath = $this->tempManager->getTemporaryFile();
			[$body, $received] = $this->spool($operation, $content, $spoolPath, $declared ?? $room);
			\assert(is_string($spoolPath), 'spool() refuses a temporary file that could not be made');
		} catch (\Throwable $e) {
			if (is_string($spoolPath)) {
				@unlink($spoolPath);
			}
			throw $e;
		} finally {
			fclose($content);
		}
		$spooled = new SpooledBody($body, $received, $spoolPath);

		// A body cut short (the editor gave up, the connection dropped) would replace the
		// document with a broken one.
		if ($declared !== null && $received !== $declared) {
			$spooled->discard();
			$this->logger->warning('{operation} body for file {fileId} has {received} bytes, not the {declared} it declared', [
				'operation' => $operation, 'fileId' => $fileId, 'received' => $received, 'declared' => $declared,
			]);
			return new JSONResponse(['message' => 'Incomplete request body'], Http::STATUS_BAD_REQUEST);
		}
		if ($declared === null && $room !== null && $received > $room) {
			$spooled->discard();
			return self::notEnoughStorage();
		}
		// Without a Content-Length, PHP-FPM and php-cgi give the script an empty body whatever the
		// editor sent, so an empty body can't be told from a lost one, even for a document that is still
		// empty: an editor saving into it would get 200 and keep nothing. A deliberate empty save says so.
		if ($declared === null && $received === 0) {
			$spooled->discard();
			// Behind a front end that drops the length, every save lands here: once per file in five minutes as a warning.
			$this->logThrottle->allows('wopi-' . strtolower($operation) . '-empty-without-length-' . $fileId, 300)
				? $this->logger->warning('{operation} for file {fileId} arrived empty without a Content-Length; nothing was written', ['operation' => $operation, 'fileId' => $fileId])
				: $this->logger->debug('{operation} for file {fileId} arrived empty without a Content-Length; nothing was written', ['operation' => $operation, 'fileId' => $fileId]);
			return new JSONResponse(['message' => 'An empty save needs a Content-Length'], Http::STATUS_LENGTH_REQUIRED);
		}

		return $spooled;
	}

	/**
	 * The answer refusing a save of $file under its WOPI lock, or null if the request may save it.
	 */
	private function lockRefusal(int $fileId, File $file): ?JSONResponse {
		// If a non-expired lock exists the client must supply the matching lock ID.
		$existingLock = $this->wopiLockMapper->findByFileId($fileId);
		if ($existingLock !== null && !$existingLock->isExpired()) {
			if ($this->request->getHeader('X-WOPI-Lock') !== $existingLock->getLockId()) {
				return $this->lockConflict($existingLock->getLockId(), 'File is locked');
			}
			return null;
		}

		// Per WOPI spec §3.3.5.3: a non-empty file must be locked before it can be saved.
		if ($file->getSize() > 0) {
			return $this->lockConflict('', 'A lock is required to save a non-empty file');
		}
		return null;
	}

	/**
	 * As lockRefusal(), just before the write. By now the save must hold a lock, also for an empty file:
	 * office's own ($officeHoldsLock) or the session's.
	 */
	private function writeRefusal(int $fileId, File $file, bool $officeHoldsLock): ?JSONResponse {
		if (!$officeHoldsLock) {
			$holder = $this->currentLockId($fileId);
			if ($holder === '') {
				return $this->lockConflict('', 'The save holds no lock on the file');
			}
			return $holder === $this->request->getHeader('X-WOPI-Lock') ? null : $this->lockConflict($holder, 'File is locked');
		}
		return $file->getSize() > 0 ? $this->lockConflict('', 'A lock is required to save a non-empty file') : null;
	}

	/**
	 * Copy the request body to $path, reading at most one byte past $limit, and return the copy,
	 * rewound, with the number of bytes read.
	 *
	 * @param resource $content
	 * @return array{resource, int}
	 * @throws \RuntimeException
	 */
	private function spool(string $operation, $content, string|false $path, ?int $limit): array {
		$body = $path === false ? false : fopen($path, 'w+b');
		if ($body === false) {
			throw new \RuntimeException('Could not create a temporary file for the ' . $operation . ' body');
		}
		// A write that stops short, as on a full disk, makes the copy return false.
		$copied = stream_copy_to_stream($content, $body, $limit === null ? null : min($limit, PHP_INT_MAX - 1) + 1);
		if ($copied === false || !rewind($body)) {
			fclose($body);
			throw new \RuntimeException('Could not copy the ' . $operation . ' body to a temporary file; is the temporary directory full?');
		}
		return [$body, $copied];
	}

	/**
	 * The session's file, if the session may still write it.
	 *
	 * @throws WopiRequestRefused
	 */
	private function fileStillWritable(): File {
		$access = $this->sessionAccess->reread($this->context()->token, Rights::of(WopiRight::Write));
		if (!$access->rights->has(WopiRight::Write)) {
			throw WopiRequestRefused::forbidden('The session lost the Write right while the file was uploaded');
		}
		return $access->file;
	}

	/**
	 * As fileStillWritable, for a Save As: the session's file, if the session may still save a copy.
	 *
	 * @throws WopiRequestRefused
	 */
	private function fileStillCopyable(): File {
		$access = $this->sessionAccess->reread($this->context()->token, Rights::of(WopiRight::WriteRelative));
		if (!$access->rights->has(WopiRight::WriteRelative)) {
			throw WopiRequestRefused::notImplemented('The session lost the right to save a copy while it was uploaded');
		}
		return $access->file;
	}

	/**
	 * WOPI lock operations — all arrive as POST wopi/files/{fileId} with
	 * an X-WOPI-Override header selecting the operation.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[PublicPage]
	#[FrontpageRoute(verb: 'POST', url: 'wopi/files/{fileId}')]
	#[WopiOverrideEndpoint]
	public function executeOperation(
		int $fileId,
	): Http\Response {
		$context = $this->context();
		$override = $context->override ?? throw new \LogicException('The gate admitted an operation without an override');
		$lockId = $this->request->getHeader('X-WOPI-Lock');

		// No default arm: the gate answers unsupported overrides, and every WopiOverride case is handled here.
		return match ($override) {
			WopiOverride::Lock => $this->handleLock($fileId, $context->file, $lockId),
			WopiOverride::Unlock => $this->handleUnlock($fileId, $lockId),
			WopiOverride::RefreshLock => $this->handleRefreshLock($fileId, $context->file, $lockId),
			WopiOverride::GetLock => $this->handleGetLock($fileId),
			WopiOverride::RenameFile => $this->handleRenameFile($fileId, $context->file),
			WopiOverride::PutRelative => $this->handlePutRelative($fileId, $context->file),
		};
	}

	/**
	 * PutRelativeFile: a new file from the request body, beside the document or in the user's own folder.
	 * X-WOPI-SuggestedTarget (what editors send) gets a free name; X-WOPI-RelativeTarget is used as given
	 * and never overwrites.
	 */
	private function handlePutRelative(int $fileId, File $source): Http\Response {
		$suggested = $this->request->getHeader('X-WOPI-SuggestedTarget');
		$exact = $this->request->getHeader('X-WOPI-RelativeTarget');
		if (($suggested === '') === ($exact === '')) {
			return new JSONResponse(['message' => 'Send one of X-WOPI-SuggestedTarget and X-WOPI-RelativeTarget'], Http::STATUS_BAD_REQUEST);
		}
		// Overwriting isn't supported; asking for it matters only when the exact target exists.
		$overwrite = $exact !== '' && strcasecmp($this->request->getHeader('X-WOPI-OverwriteRelativeTarget'), 'true') === 0;

		$name = $exact !== '' ? WopiFileName::decode($exact) : WopiFileName::suggested($suggested, $source->getName());
		if ($name !== null && $exact === '') {
			$name = WopiFileName::repaired($this->filenameValidator, $name);
		}
		if ($name === null || trim($name) === '' || !WopiFileName::isAllowed($this->filenameValidator, $name)) {
			return new JSONResponse(['message' => 'The target file name is not allowed'], Http::STATUS_BAD_REQUEST);
		}

		$creator = $this->context()->token;
		try {
			$folder = $this->relativeFiles->folderFor($source, (string)$creator->getEditorUid());
			$spooled = $this->receiveBody('PutRelativeFile', $fileId, self::freeSpaceAt($folder));
			if ($spooled instanceof JSONResponse) {
				return $spooled;
			}
			try {
				$copy = $this->relativeFiles->create($folder, function () use ($creator, $spooled): Folder {
					// Chosen again: the folder can have become read-only since the request came. The user's
					// own folder takes the copy then, and can have less room.
					$folder = $this->relativeFiles->folderFor($this->fileStillCopyable(), (string)$creator->getEditorUid());
					if (!self::fits($spooled, $folder)) {
						throw new NotEnoughSpaceException();
					}
					return $folder;
				}, $name, $exact !== '', $spooled->stream);
			} finally {
				$spooled->discard();
			}

			return new JSONResponse($this->relativeFiles->describe($copy, $creator));
		} catch (WopiRequestRefused $e) {
			// The gate answers it, from its status table.
			throw $e;
		} catch (RelativeTargetExistsException $e) {
			if ($overwrite) {
				return new JSONResponse(['message' => 'Overwriting a file is not supported'], Http::STATUS_NOT_IMPLEMENTED);
			}
			$response = new JSONResponse(['message' => 'A file with the requested name already exists'], Http::STATUS_CONFLICT);
			$response->addHeader('X-WOPI-Lock', $this->currentLockId($e->fileId));
			return $response;
		} catch (FreeNameNotAllowedException) {
			return new JSONResponse(['message' => 'The target file name is not allowed'], Http::STATUS_BAD_REQUEST);
		} catch (NotEnoughSpaceException) {
			return self::notEnoughStorage();
		} catch (NotPermittedException) {
			return new JSONResponse(['message' => 'The new file can\'t be created here'], Http::STATUS_FORBIDDEN);
		} catch (LockedException|StorageNotAvailableException $e) {
			throw WopiRequestRefused::unavailable('The folder for the new file is busy or unavailable', $e);
		} catch (\Throwable $e) {
			$this->logger->error('PutRelativeFile for file {fileId} failed', ['fileId' => $fileId, 'exception' => $e]);
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * A granted lock also locks the file in Files (FilesLockMirror). A file another user or app
	 * has locked there is refused: its saves would fail on that lock.
	 */
	private function handleLock(int $fileId, File $file, string $lockId): Http\Response {
		if ($lockId === '') {
			return new JSONResponse(['error' => 'X-WOPI-Lock is required'], Http::STATUS_BAD_REQUEST);
		}
		if (SaveLock::isOffices($lockId)) {
			// It would be taken for the lock of a save: hidden, and waited for by every other LOCK.
			return new JSONResponse(['error' => 'X-WOPI-Lock has a prefix that is reserved'], Http::STATUS_BAD_REQUEST);
		}

		$oldLockId = $this->request->getHeader('X-WOPI-OldLock');
		if ($oldLockId !== '') {
			// UnlockAndRelock
			$holder = $this->wopiLockMapper->relock($fileId, $oldLockId, $lockId);
			if ($holder !== null) {
				return $this->lockConflict($holder, 'Lock mismatch on UnlockAndRelock');
			}
			$this->holdInFiles($file);
			return $this->lockOkResponse();
		}

		// An editor that refreshes its lock with LOCK (Collabora does) already holds it: kept as on
		// REFRESH_LOCK, as refusing it now would drop a session that is editing. One statement both
		// checks and extends it, so an UNLOCK can't come in between.
		if ($this->wopiLockMapper->refresh($fileId, $lockId) === null) {
			$this->holdInFiles($file);
			return $this->lockOkResponse();
		}
		$holder = $this->saveLock->lockAfterSave($fileId, $lockId, function () use (&$file): void {
			$access = $this->sessionAccess->reread($this->context()->token, Rights::of(WopiRight::Write));
			if (!$access->rights->has(WopiRight::Write)) {
				throw WopiRequestRefused::forbidden('The session lost the Write right while its LOCK waited for a save');
			}
			$file = $access->file;
		});
		if ($holder !== null) {
			return $this->lockConflict($holder, 'File is locked by another client');
		}
		if (!$this->filesLock->hold($file)) {
			$this->wopiLockMapper->unlock($fileId, $lockId);
			return $this->lockConflict('', 'File is locked in Files by another user or app');
		}
		return $this->lockOkResponse();
	}

	private function handleUnlock(int $fileId, string $lockId): Http\Response {
		if ($lockId === '') {
			return new JSONResponse(['error' => 'X-WOPI-Lock is required'], Http::STATUS_BAD_REQUEST);
		}

		// Expired rather than deleted, until the lock is released in Files: a release that fails is
		// retried by ReleaseExpiredLocksJob, as the row is still there.
		$holder = $this->wopiLockMapper->expire($fileId, $lockId);
		if ($holder !== null) {
			return $this->lockConflict($holder, 'Lock mismatch');
		}
		if ($this->filesLock->release($fileId)) {
			try {
				$this->wopiLockMapper->deleteExpiredByFileId($fileId);
			} catch (\Throwable $e) {
				// The lock has ended either way, and ReleaseExpiredLocksJob removes the row.
				$this->logger->warning('Could not remove the ended lock on file {fileId}', ['fileId' => $fileId, 'exception' => $e]);
			}
		}
		return $this->lockOkResponse();
	}

	private function handleRefreshLock(int $fileId, File $file, string $lockId): Http\Response {
		if ($lockId === '') {
			return new JSONResponse(['error' => 'X-WOPI-Lock is required'], Http::STATUS_BAD_REQUEST);
		}

		$holder = $this->wopiLockMapper->refresh($fileId, $lockId);
		if ($holder !== null) {
			return $this->lockConflict($holder, 'Lock mismatch on RefreshLock');
		}
		// Also takes the lock in Files if it went missing, such as when files_lock was enabled mid-session.
		$this->holdInFiles($file);
		return $this->lockOkResponse();
	}

	/**
	 * For a session that keeps its lock. Should another user or app have locked the file in Files
	 * meanwhile, the session keeps it all the same: its saves fail on that lock, which is how the
	 * editor learns of it.
	 */
	private function holdInFiles(File $file): void {
		if ($this->filesLock->hold($file)) {
			return;
		}
		$context = ['fileId' => $file->getId()];
		if ($this->logThrottle->allows('wopi-lock-without-files-lock-' . $file->getId(), 86400)) {
			$this->logger->warning('File {fileId} is locked in Files by another user or app while an editing session holds its WOPI lock (repeats within a day are logged at debug level)', $context);
		} else {
			$this->logger->debug('File {fileId} is locked in Files by another user or app while an editing session holds its WOPI lock', $context);
		}
	}

	private function handleGetLock(int $fileId): Http\Response {
		$response = new JSONResponse([]);
		$response->addHeader('X-WOPI-Lock', $this->currentLockId($fileId));
		return $response;
	}

	/** The WOPI lock on $fileId, or '' when it has none or it has expired. */
	private function currentLockId(int $fileId): string {
		$existing = $this->wopiLockMapper->findByFileId($fileId);
		return ($existing !== null && !$existing->isExpired()) ? SaveLock::shown($existing->getLockId()) : '';
	}

	/**
	 * The longest name a rename can ask for, in bytes: RenameFile keeps the extension, and
	 * Nextcloud takes file names up to 250 bytes.
	 */
	private static function nameMaxLength(string $currentName): int {
		$extension = pathinfo($currentName, PATHINFO_EXTENSION);
		return WopiFileName::MAX_BYTES - ($extension !== '' ? strlen($extension) + 1 : 0);
	}

	private function handleRenameFile(int $fileId, File $file): Http\Response {
		$requestedName = $this->request->getHeader('X-WOPI-RequestedName');
		if ($requestedName === '') {
			return new JSONResponse(['error' => 'X-WOPI-RequestedName is required'], Http::STATUS_BAD_REQUEST);
		}

		try {
			$folder = $file->getParent();
			// move() writes over a file that has the name, so picking a free one and moving hold the folder.
			return $this->folderLock->whileHeld($folder, fn (): Http\Response => $this->renameIn($folder, $fileId, $requestedName), self::RENAME_WAIT_SECONDS);
		} catch (WopiRequestRefused $e) {
			// The gate answers it, from its status table.
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->error('RenameFile for file {fileId} failed', ['fileId' => $fileId, 'exception' => $e]);
			return new JSONResponse([], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * The rename itself, in a folder that may have been waited for: the file, the rights to it, its
	 * lock and its name are looked up here and not before.
	 *
	 * @throws WopiRequestRefused
	 */
	private function renameIn(Folder $folder, int $fileId, string $requestedName): Http\Response {
		$access = $this->sessionAccess->reread($this->context()->token, Rights::of(WopiRight::Rename));
		if (!$access->rights->has(WopiRight::Rename)) {
			throw WopiRequestRefused::forbidden('The session lost the right to rename while it waited for the folder');
		}
		$file = $access->file;

		$newBaseName = (string)WopiFileName::decode($requestedName);
		// Euro-Office cuts a name to FileNameMaxLength in UTF-16 code units, which in UTF-8 can be
		// up to three times as many bytes. Keep the longest start that fits, on a character
		// boundary, and answer with the name that was kept.
		$newBaseName = mb_strcut($newBaseName, 0, max(0, self::nameMaxLength($file->getName())), 'UTF-8');
		$extension = pathinfo($file->getName(), PATHINFO_EXTENSION);
		$newName = $extension !== '' ? $newBaseName . '.' . $extension : $newBaseName;
		// A name that isn't valid UTF-7 decodes to null, refused here as an empty one.
		if ($newBaseName === '' || !WopiFileName::isAllowed($this->filenameValidator, $newName)) {
			return $this->nameRefused();
		}

		// Lock check: an active lock must be matched by the client's X-WOPI-Lock.
		$lockId = $this->request->getHeader('X-WOPI-Lock');
		$existing = $this->wopiLockMapper->findByFileId($fileId);
		if ($existing !== null && !$existing->isExpired()) {
			if ($lockId !== $existing->getLockId()) {
				return $this->lockConflict($existing->getLockId(), 'File is locked');
			}
		}

		// The folder that is held is the one the file was in when the request came.
		$parent = $file->getParent();
		if ($parent->getId() !== $folder->getId()) {
			return $this->lockConflict($this->currentLockId($fileId), 'The file was moved to another folder');
		}
		if (FreeName::isTakenBy($file, $parent, $newName)) {
			return new JSONResponse(['Name' => $file->getName()]);
		}
		try {
			$newPath = $parent->getPath() . '/' . FreeName::in($this->filenameValidator, $parent, $newName);
		} catch (FreeNameNotAllowedException) {
			return $this->nameRefused();
		}

		try {
			$this->lockManager->runInScope(
				new LockContext($file, \OCP\Files\Lock\ILock::TYPE_APP, 'office'),
				static function () use (&$file, $newPath): void {
					$file = $file->move($newPath);
				},
			);
		} catch (OwnerLockedException) {
			return $this->lockConflict('', 'File is locked by another user');
		} catch (LockedException $e) {
			// By files_lock for a Files lock of someone else's, or by core while the file is in use.
			$this->logger->warning('Rejected rename of file {fileId}: locked in Files by another user or app, or in use', ['fileId' => $fileId, 'error' => ErrorKind::of($e)]);
			return $this->lockConflict('', 'File is locked');
		}

		return new JSONResponse(['Name' => $file->getName()]);
	}

	private function nameRefused(): JSONResponse {
		$response = new JSONResponse([], Http::STATUS_BAD_REQUEST);
		$response->addHeader('X-WOPI-InvalidFileNameError', 'File name is not allowed');
		return $response;
	}

	/**
	 * The admin's file name rules (forbidden characters, names and extensions) apply to the
	 * full name, extension included. They also cover path separators and control characters.
	 */
	private function lockOkResponse(): JSONResponse {
		return new JSONResponse([]);
	}

	private function lockConflict(string $currentLockId, string $reason): JSONResponse {
		$response = new JSONResponse([], Http::STATUS_CONFLICT);
		$response->addHeader('X-WOPI-Lock', SaveLock::shown($currentLockId));
		$response->addHeader('X-WOPI-LockFailureReason', $reason);
		return $response;
	}

	private function getFileRange(File $file, string $rangeHeader): Http\Response {
		// getSize() is int|float only for sizes beyond PHP_INT_MAX on 32-bit builds.
		$size = (int)$file->getSize();
		if (preg_match('/bytes=(\d+)-(\d+)?/', $rangeHeader, $m)) {
			$start = (int)$m[1];
			$end = isset($m[2]) ? (int)$m[2] : $size - 1;
			// Clamp end to actual file size to produce a correct Content-Range header (RFC 7233).
			$end = min($end, $size - 1);

			// RFC 7233 §4.4: return 416 if range is unsatisfiable.
			if ($start >= $size || $start > $end) {
				$response = new Http\Response();
				$response->setStatus(416);
				$response->addHeader('Content-Range', "bytes */{$size}");
				return $response;
			}

			$length = (int)($end - $start + 1);

			$fp = $file->fopen('rb');
			if ($fp === false) {
				$r = new Http\Response();
				$r->setStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
				return $r;
			}
			try {
				$rangeStream = fopen('php://temp', 'w+b');
				if ($rangeStream === false) {
					$r = new Http\Response();
					$r->setStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
					return $r;
				}
				try {
					stream_copy_to_stream($fp, $rangeStream, $length, $start);
					fseek($rangeStream, 0);

					$response = new StreamResponse($rangeStream);
					$response->setStatus(Http::STATUS_PARTIAL_CONTENT);
					$response->addHeader('Content-Type', 'application/octet-stream');
					$response->addHeader('Content-Range', "bytes {$start}-{$end}/{$size}");
					$response->addHeader('Content-Length', (string)$length);
					$response->addHeader('Accept-Ranges', 'bytes');
					return $response;
				} catch (\Throwable $e) {
					fclose($rangeStream);
					throw $e;
				}
			} finally {
				fclose($fp);
			}
		}

		$resource = $file->fopen('rb');
		if ($resource === false) {
			$r = new Http\Response();
			$r->setStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
			return $r;
		}
		$response = new StreamResponse($resource);
		$response->addHeader('Content-Type', 'application/octet-stream');
		return $response;
	}

	/**
	 * Write file content while acquiring an advisory ILockManager lock if available.
	 * Falls back to writing without a lock when no provider is registered.
	 */
	private function writeWithLock(File $file, callable $write): void {
		try {
			$this->lockManager->runInScope(
				new LockContext($file, \OCP\Files\Lock\ILock::TYPE_APP, 'office'),
				$write,
			);
		} catch (NoLockProviderException|PreConditionNotMetException) {
			$write();
		} catch (OwnerLockedException $e) {
			throw new LockedException($file->getPath(), $e);
		}
	}

	/**
	 * Compare at second resolution rather than as strings, so the check doesn't depend on the editor
	 * echoing our exact ISO 8601 format (richdocuments emits microseconds, this app milliseconds).
	 */
	private function isCurrentTimestamp(string $editorTimestamp, File $file): bool {
		try {
			return (new \DateTimeImmutable($editorTimestamp))->getTimestamp() === $file->getMTime();
		} catch (\Exception) {
			return false;
		}
	}

	/**
	 * @return resource|false
	 */
	protected function openRequestBody() {
		return fopen('php://input', 'rb');
	}

	/**
	 * The origin of the address the token was issued for. Tokens are always issued with one; for a
	 * session without, the editor gets a fixed value that is no origin, so it matches no message
	 * against it: never an empty one, which an editor takes as any origin, nor the address itself.
	 */
	private function postMessageOrigin(Wopi $wopi): string {
		$origin = self::origin($wopi->getServerHost());
		if ($origin !== null) {
			return $origin;
		}
		// CheckFileInfo comes again and again in a session: once a day per session is enough.
		if ($this->logThrottle->allows('wopi-no-origin-' . $wopi->getId(), 86400)) {
			$this->logger->warning('The WOPI session for file {fileId} has no address origin to send as PostMessageOrigin; the editor will not take messages from the page', ['fileId' => $wopi->getFileid()]);
		}
		return self::NO_ORIGIN;
	}

	/**
	 * Scheme, host and port, as a browser gives a message's origin. The token's address keeps the
	 * web root, and an editor that compares origins as strings drops every message from the host
	 * page on an install under one.
	 */
	private static function origin(string $serverHost): ?string {
		$parts = parse_url($serverHost);
		if (!is_array($parts)) {
			return null;
		}
		$scheme = strtolower($parts['scheme'] ?? '');
		$host = strtolower($parts['host'] ?? '');
		if ($scheme === '' || $host === '') {
			return null;
		}
		$port = $parts['port'] ?? null;
		$defaultPort = ['http' => 80, 'https' => 443][$scheme] ?? null;
		if ($port === $defaultPort) {
			$port = null;
		}
		return $scheme . '://' . $host . ($port !== null ? ':' . $port : '');
	}

	private function toISO8601(int $timestamp): string {
		return (new \DateTime('@' . $timestamp))->format('Y-m-d\TH:i:s.000\Z');
	}
}
