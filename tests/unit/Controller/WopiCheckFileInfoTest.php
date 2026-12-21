<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Controller;

use OCA\Office\Controller\WopiController;
use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiLockMapper;
use OCA\Office\Service\LogThrottle;
use OCA\Office\Service\WopiAccessResolver;
use OCA\Office\Service\WopiSessionAccess;
use OCA\Office\Service\WopiUserScope;
use OCA\Office\Tests\Unit\Support\StoredSession;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRequestContext;
use OCA\Office\Wopi\WopiRight;
use OCP\Encryption\IManager as IEncryptionManager;
use OCP\Files\File;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Lock\ILockManager;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Each right-shaped CheckFileInfo key follows its own right, and nothing else.
 */
final class WopiCheckFileInfoTest extends TestCase {
	private const KEYS = [
		'UserCanWrite', 'EnableOwnerTermination', 'SupportsRename', 'UserCanRename',
		'HideExportOption', 'DisableExport', 'DisablePrint', 'HidePrintOption', 'DisableCopy', 'CopyPasteRestrictions',
	];

	private const EVERYTHING = [
		'UserCanWrite' => true, 'EnableOwnerTermination' => true, 'SupportsRename' => true, 'UserCanRename' => true,
		'HideExportOption' => false, 'DisableExport' => false, 'DisablePrint' => false, 'HidePrintOption' => false,
		'DisableCopy' => false, 'CopyPasteRestrictions' => null,
	];

	/** @return array<string, array{list<WopiRight>, array<string, bool|string|null>}> */
	public static function missingRights(): array {
		return [
			'every right' => [[], []],
			'no Write' => [[WopiRight::Write], ['UserCanWrite' => false, 'EnableOwnerTermination' => false]],
			'no Rename' => [[WopiRight::Rename], ['UserCanRename' => false]],
			'no Export' => [[WopiRight::Export], ['HideExportOption' => true, 'DisableExport' => true]],
			'no Print' => [[WopiRight::Print], ['DisablePrint' => true, 'HidePrintOption' => true]],
			'no Copy' => [[WopiRight::Copy], ['DisableCopy' => true, 'CopyPasteRestrictions' => 'BlockAll']],
			// GetFile's right: the editor's own download and export are Export.
			'no Download' => [[WopiRight::Download], []],
		];
	}

	/**
	 * @param list<WopiRight> $missing
	 * @param array<string, bool|string|null> $changed
	 */
	#[DataProvider('missingRights')]
	public function testEachKeyFollowsItsRight(array $missing, array $changed): void {
		$data = $this->checkFileInfo(Rights::of(...array_filter(WopiRight::cases(), static fn (WopiRight $right): bool => !in_array($right, $missing, true))), $this->userToken());

		$actual = [];
		foreach (self::KEYS as $key) {
			$actual[$key] = $data[$key] ?? null;
		}
		$this->assertSame(array_merge(self::EVERYTHING, $changed), $actual);
	}

	public function testAShareSessionNeverOffersOwnerTermination(): void {
		$token = $this->userToken();
		$token->setShareToken('link-token');

		$data = $this->checkFileInfo(Rights::of(...WopiRight::cases()), $token);

		$this->assertTrue($data['UserCanWrite']);
		$this->assertTrue($data['UserCanRename'], 'the rights decide renaming, not the kind of session');
		$this->assertFalse($data['EnableOwnerTermination']);
	}

	/** @return array<string, array{string, int}> */
	public static function namesAndTheLongestRename(): array {
		// RenameFile keeps the extension; Nextcloud takes names up to 250 bytes.
		return [
			'a .docx' => ['report.docx', 245],
			'no extension' => ['notes', 250],
			'two dots' => ['archive.tar.gz', 247],
		];
	}

	#[DataProvider('namesAndTheLongestRename')]
	public function testAdvertisesTheLongestNameARenameCanAskFor(string $name, int $maxLength): void {
		$this->assertSame($maxLength, $this->checkFileInfo(Rights::of(...WopiRight::cases()), $this->userToken(), $name)['FileNameMaxLength'] ?? null);
	}

	private function userToken(): Wopi {
		$wopi = new Wopi();
		$wopi->setFileid(82);
		$wopi->setOwnerUid('alice');
		$wopi->setEditorUid('alice');
		$wopi->setServerHost('http://editor.local/');
		return StoredSession::issuedWith($wopi);
	}

	/** For a controller whose PutFile isn't called. */
	private function idleSessionAccess(): WopiSessionAccess {
		return new WopiSessionAccess(
			new WopiUserScope($this->createMock(IUserSession::class), $this->createMock(IEncryptionManager::class), $this->createMock(IAppConfig::class)),
			new WopiAccessResolver($this->createMock(IRootFolder::class), $this->createMock(IShareManager::class), $this->createMock(IUserManager::class)),
		);
	}

	/** @return array<string, mixed> */
	private function checkFileInfo(Rights $rights, Wopi $token, string $name = 'report.docx'): array {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getMTime')->willReturn(1700000000);
		$editor = $this->createMock(IUser::class);
		$editor->method('getDisplayName')->willReturn('Alice');
		$lockManager = $this->createMock(ILockManager::class);
		$lockManager->method('getLocks')->willReturn([]);

		$controller = new WopiController('office', $this->createMock(IRequest::class), $this->createMock(WopiLockMapper::class), $lockManager, $this->createMock(LoggerInterface::class), $this->createMock(IFilenameValidator::class), $this->idleSessionAccess(), $this->createMock(ITempManager::class), new LogThrottle($this->createMock(ICacheFactory::class)));
		$controller->setRequestContext(new WopiRequestContext($token, $file, $rights, $editor));

		$data = $controller->checkFileInfo()->getData();
		$this->assertIsArray($data);
		return $data;
	}
}
