<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Office\Tests\Unit\Wopi;

use OCA\Office\Tests\Unit\Support\RightsList;
use OCA\Office\Wopi\Rights;
use OCA\Office\Wopi\WopiRight;
use PHPUnit\Framework\TestCase;

final class RightsTest extends TestCase {
	public function testHoldsExactlyTheRightsItWasMadeOf(): void {
		$rights = Rights::of(WopiRight::Read, WopiRight::Write);

		$this->assertSame([WopiRight::Read, WopiRight::Write], RightsList::of($rights));
		$this->assertTrue($rights->has(WopiRight::Write));
		$this->assertFalse($rights->has(WopiRight::Rename));
	}

	public function testAllHoldsEveryRight(): void {
		$this->assertSame(WopiRight::cases(), RightsList::of(Rights::all()));
	}

	public function testIntersectKeepsOnlyTheRightsInBoth(): void {
		$live = Rights::of(WopiRight::Read, WopiRight::Write, WopiRight::Download);
		$ceiling = Rights::of(WopiRight::Read, WopiRight::Download, WopiRight::Print);

		$this->assertSame([WopiRight::Read, WopiRight::Download], RightsList::of($live->intersect($ceiling)));
		$this->assertSame([WopiRight::Read, WopiRight::Download], RightsList::of($ceiling->intersect($live)));
	}

	public function testWithAndWithoutLeaveTheOriginalAlone(): void {
		$rights = Rights::of(WopiRight::Read, WopiRight::Write);

		$this->assertSame([WopiRight::Read, WopiRight::Write, WopiRight::Rename], RightsList::of($rights->with(WopiRight::Rename)));
		$this->assertSame([WopiRight::Read], RightsList::of($rights->without(WopiRight::Write, WopiRight::Rename)));
		$this->assertSame([WopiRight::Read, WopiRight::Write], RightsList::of($rights));
	}
}
