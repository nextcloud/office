<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Middleware;

use OCA\Office\Controller\SettingsController;
use OCA\Office\Controller\WopiController;
use OCA\Office\Db\PostponedSaves;
use OCA\Office\Db\Wopi;
use OCA\Office\Db\WopiMapper;
use OCA\Office\Exception\ExpiredTokenException;
use OCA\Office\Exception\UnknownTokenException;
use OCA\Office\Http\AccessTokenReader;
use OCA\Office\Middleware\SaveFailureMiddleware;
use OCA\Office\Service\SaveFailure;
use OCA\Office\Service\SaveFailureLog;
use OCA\Office\Service\WopiProofOutcome;
use OCA\Office\Service\WopiRequestProof;
use OCA\Office\Service\WopiTokenLookup;
use OCA\Office\Tests\Unit\Support\AppConfigFake;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SaveFailureMiddlewareTest extends TestCase {
	use AppConfigFake;

	private const int NOW = 1_800_000_000;

	/** @var array<string, string> */
	private array $headers = [];
	private WopiMapper&MockObject $wopiMapper;
	private WopiTokenLookup $tokenLookup;
	private SaveFailureLog $log;
	private ITimeFactory $time;
	private PostponedSaves&MockObject $postponedSaves;
	private WopiRequestProof $requestProof;
	private SaveFailureMiddleware $middleware;
	private WopiController $controller;

	protected function setUp(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name, mixed $default = null): mixed => match ($name) {
			'access_token' => 'tok123',
			'fileId' => '82',
			default => $default,
		});
		$request->method('getHeader')->willReturnCallback(fn (string $name): string => $this->headers[$name] ?? '');
		$this->wopiMapper = $this->createMock(WopiMapper::class);
		$this->tokenLookup = new WopiTokenLookup(new AccessTokenReader($request), $this->wopiMapper);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$this->time = $time;
		$this->postponedSaves = $this->createMock(PostponedSaves::class);
		$this->log = new SaveFailureLog($this->fakeAppConfig(), $time, $this->postponedSaves);
		$this->requestProof = new WopiRequestProof();
		// The editor signed, as Euro-Office and Collabora do; the proof cases below change it.
		$this->requestProof->record(WopiProofOutcome::Verified);
		$this->middleware = new SaveFailureMiddleware($request, $this->tokenLookup, $this->log, $this->requestProof, $time);
		$this->controller = $this->createMock(WopiController::class);
	}

	private function tokenLookedUpAs(Wopi|UnknownTokenException|ExpiredTokenException $outcome): void {
		$outcome instanceof Wopi
			? $this->wopiMapper->method('getWopiForToken')->willReturn($outcome)
			: $this->wopiMapper->method('getWopiForToken')->willThrowException($outcome);
		try {
			$this->tokenLookup->find();
		} catch (UnknownTokenException|ExpiredTokenException) {
		}
	}

	private function answer(string $methodName, int $status): JSONResponse {
		$response = new JSONResponse([], $status);
		$this->assertSame($response, $this->middleware->afterController($this->controller, $methodName, $response), 'the answer is passed on unchanged');
		$this->assertSame($status, $response->getStatus());
		return $response;
	}

	public function testRecordsAPutFileRefusedForALiveSession(): void {
		$this->tokenLookedUpAs(new Wopi());

		$this->answer('putFile', 409);

		$this->assertEquals(new SaveFailure(SaveFailure::PUT_FILE, 409, self::NOW), $this->log->last());
	}

	public function testRecordsAPutFileRefusedForAnExpiredToken(): void {
		$this->tokenLookedUpAs(new ExpiredTokenException('expired'));

		$this->answer('putFile', 401);

		$this->assertEquals(new SaveFailure(SaveFailure::PUT_FILE, 401, self::NOW), $this->log->last());
	}

	public function testDoesNotRecordARequestWithAnUnknownToken(): void {
		$this->tokenLookedUpAs(new UnknownTokenException('unknown'));

		$this->answer('putFile', 401);

		$this->assertNull($this->log->last());
	}

	public function testDoesNotRecordOrLookUpARequestRefusedBeforeItsTokenWasRead(): void {
		// The allowlist refuses before anyone looks the token up; recording must not query it.
		$this->wopiMapper->expects($this->never())->method('getWopiForToken');

		$this->answer('putFile', 403);

		$this->assertNull($this->log->last());
	}

	public function testDoesNotRecordASuccessfulSave(): void {
		$this->tokenLookedUpAs(new Wopi());

		$this->answer('putFile', 200);

		$this->assertNull($this->log->last());
	}

	/** PutRelativeFile (Save As) arrives as an override of the file endpoint. */
	public function testRecordsASignedPutRelativeFileForAFileThatIsGone(): void {
		$this->tokenLookedUpAs(new Wopi());
		$this->headers['X-WOPI-Override'] = 'PUT_RELATIVE';

		$this->answer('executeOperation', 404);

		$this->assertEquals(new SaveFailure(SaveFailure::PUT_RELATIVE_FILE, 404, self::NOW), $this->log->last());
	}

	public function testDoesNotRecordAnOperationOfficeDoesNotOffer(): void {
		$this->tokenLookedUpAs(new Wopi());
		$this->headers['X-WOPI-Override'] = 'PUT_RELATIVE';

		$this->answer('executeOperation', 501);

		$this->assertNull($this->log->last());
	}

	public function testDoesNotRecordOtherOperationsOrEndpoints(): void {
		$this->tokenLookedUpAs(new Wopi());
		$this->headers['X-WOPI-Override'] = 'UNLOCK';

		$this->answer('executeOperation', 409);
		$this->answer('getFile', 404);
		$this->answer('checkFileInfo', 401);

		$this->assertNull($this->log->last());
	}

	public function testIgnoresOtherControllers(): void {
		$this->tokenLookedUpAs(new Wopi());
		$response = new JSONResponse([], 500);

		$this->middleware->afterController($this->createMock(SettingsController::class), 'putFile', $response);

		$this->assertNull($this->log->last());
	}

	/** @return array<string, array{WopiProofOutcome}> */
	public static function proofOutcomesThatRecord(): array {
		return [
			'the editor publishes no keys' => [WopiProofOutcome::NoKeys],
			'signed by the editor' => [WopiProofOutcome::Verified],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('proofOutcomesThatRecord')]
	public function testRecordsARefusedSaveThatIsSignedOrFromAnEditorWithoutKeys(WopiProofOutcome $outcome): void {
		$this->requestProof->record($outcome);
		$this->tokenLookedUpAs(new ExpiredTokenException());

		$this->answer('putFile', 401);

		$this->assertEquals(new SaveFailure(SaveFailure::PUT_FILE, 401, self::NOW), $this->log->last());
	}

	/** An expired token sent without the editor's signature: anyone who copied it could send it. */
	public function testDoesNotRecordAnUnsignedSaveWithAnExpiredToken(): void {
		$this->requestProof->record(WopiProofOutcome::Unverified);
		$this->tokenLookedUpAs(new ExpiredTokenException());

		$this->answer('putFile', 401);

		$this->assertNull($this->log->last());
	}

	/**
	 * A live token without the editor's signature: the proof check refuses it and logs that. The
	 * record stays the editor's, so anyone with a token can't fill it or hold off a real failure.
	 */
	public function testDoesNotRecordASaveRefusedForItsSignature(): void {
		$this->requestProof->record(WopiProofOutcome::Refused);
		$this->tokenLookedUpAs(new Wopi());

		$this->answer('putFile', 403);

		$this->assertNull($this->log->last());
	}

	public function testDoesNotRecordASaveTheProofCheckNeverSaw(): void {
		$requestProof = new WopiRequestProof();
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name, mixed $default = null): mixed => $name === 'access_token' ? 'tok123' : $default);
		$middleware = new SaveFailureMiddleware($request, $this->tokenLookup, $this->log, $requestProof, $this->time);
		$this->tokenLookedUpAs(new Wopi());

		$middleware->afterController($this->controller, 'putFile', new JSONResponse([], 403));

		$this->assertNull($this->log->last());
	}

	/** The editor may send it again, so it counts only until a later save of the file is stored. */
	public function testNotesAPostponedSaveByItsFileInsteadOfRecordingIt(): void {
		$this->tokenLookedUpAs(new Wopi());
		$this->postponedSaves->expects($this->once())->method('add')->with(82, self::NOW);

		$this->answer('putFile', 503);

		$this->assertSame([], $this->appConfigValues);
	}

	public function testDoesNotNoteAPostponedSaveThatIsNotFromTheEditor(): void {
		$this->requestProof->record(WopiProofOutcome::Refused);
		$this->tokenLookedUpAs(new Wopi());
		$this->postponedSaves->expects($this->never())->method('add');

		$this->answer('putFile', 503);
	}

	public function testAStoredSaveSettlesTheOnesBeforeItArrived(): void {
		$this->tokenLookedUpAs(new Wopi());
		$this->postponedSaves->expects($this->once())->method('settle')->with(82, self::NOW);
		$this->middleware->beforeController($this->controller, 'putFile');

		$this->answer('putFile', 200);
	}

	public function testOnlyAStoredSaveSettles(): void {
		$this->tokenLookedUpAs(new Wopi());
		$this->headers['X-WOPI-Override'] = 'PUT_RELATIVE';
		$this->postponedSaves->expects($this->never())->method('settle');
		$this->middleware->beforeController($this->controller, 'putFile');

		$this->answer('putFile', 409);
		$this->answer('executeOperation', 200);
		$this->answer('getFile', 200);
	}
}
