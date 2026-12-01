<?php

use App\Data\ApiKeys;
use App\Data\KeyCaller;
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The delivery keys of the content API, the parts that need no database.
 *
 * @internal
 */
final class ApiKeysTest extends CIUnitTestCase
{
    private const KEY = 'hk_0123456789abcdef0123456789abcdef0123456789abcdef';

    public function testAKeyIsReadFromABearerHeader(): void
    {
        $this->assertSame(self::KEY, ApiKeys::fromHeader('Bearer ' . self::KEY));
        $this->assertSame(self::KEY, ApiKeys::fromHeader('  Bearer   ' . self::KEY . ' '));
        $this->assertNull(ApiKeys::fromHeader('Bearer hk_short'));
        $this->assertNull(ApiKeys::fromHeader('Bearer ' . strtoupper(self::KEY)));
        $this->assertNull(ApiKeys::fromHeader('Bearer 0123456789abcdef'));
        $this->assertNull(ApiKeys::fromHeader(self::KEY));
    }

    public function testAMistypedKeyIsStillAnsweredAsAKey(): void
    {
        $this->assertTrue(ApiKeys::claimsKey('Bearer hk_short'));
        $this->assertTrue(ApiKeys::claimsKey('Bearer ' . self::KEY));
        $this->assertFalse(ApiKeys::claimsKey('Bearer 0123456789abcdef'));
        $this->assertFalse(ApiKeys::claimsKey(''));
    }

    public function testTheHashIsSha256OfTheKey(): void
    {
        $this->assertSame(hash('sha256', self::KEY), ApiKeys::hash(self::KEY));
        $this->assertSame(64, strlen(ApiKeys::hash(self::KEY)));
    }

    public function testAKeyThatMayPreviewMayReadToo(): void
    {
        $this->assertSame(['content.read', 'content.preview'], ApiKeys::scopes(['content.preview']));
        $this->assertSame(['content.read'], ApiKeys::scopes(['content.read']));
        $this->assertSame([], ApiKeys::scopes(['entries.read', 'nonsense']));
    }

    public function testAKeyIsUsableUntilItIsRevokedOrExpired(): void
    {
        $now = Time::parse('2026-12-02 10:00:00');

        $this->assertSame('ok', ApiKeys::state(['revoked_at' => null, 'expires_at' => null], $now));
        $this->assertSame('ok', ApiKeys::state(['revoked_at' => null, 'expires_at' => '2026-12-02 10:00:01'], $now));
        $this->assertSame('expired', ApiKeys::state(['revoked_at' => null, 'expires_at' => '2026-12-02 10:00:00'], $now));
        $this->assertSame('expired', ApiKeys::state(['revoked_at' => null, 'expires_at' => '2026-12-01 09:00:00'], $now));
        $this->assertSame('revoked', ApiKeys::state(['revoked_at' => '2026-12-01 09:00:00', 'expires_at' => null], $now));
        $this->assertSame('revoked', ApiKeys::state(['revoked_at' => '2026-12-01 09:00:00', 'expires_at' => '2026-12-01 09:00:00'], $now));
    }

    public function testARowBecomesACallerWithItsModelsAndScopes(): void
    {
        $caller = ApiKeys::caller(['model_ids' => '[2,3]', 'scopes' => '["content.read"]'], [1, 2, 3, 4]);

        $this->assertTrue($caller->canRead(2));
        $this->assertTrue($caller->canRead('3'));
        $this->assertFalse($caller->canRead(1));
        $this->assertSame([1, 4], $caller->hiddenIds());
        $this->assertFalse($caller->mayPreview());
    }

    public function testAKeyWithNoModelListReadsEveryModel(): void
    {
        $caller = ApiKeys::caller(['model_ids' => null, 'scopes' => '["content.read","content.preview"]'], [1, 2]);

        $this->assertTrue($caller->canRead(1) && $caller->canRead(2));
        $this->assertSame([], $caller->hiddenIds());
        $this->assertTrue($caller->mayPreview());
    }

    public function testAKeyWithoutAReadScopeReadsNothing(): void
    {
        $caller = new KeyCaller(null, [], [1, 2]);

        $this->assertFalse($caller->canRead(1));
        $this->assertSame([1, 2], $caller->hiddenIds());
    }

    public function testAPreviewScopeCountsAsTheReadScopeButNotTheOtherWayRound(): void
    {
        $preview = new KeyCaller(null, ['content.preview'], []);
        $read    = new KeyCaller(null, ['content.read'], []);

        $this->assertTrue($preview->hasScope('content.read'));
        $this->assertTrue($preview->hasScope('content.preview'));
        $this->assertTrue($read->hasScope('content.read'));
        $this->assertFalse($read->hasScope('content.preview'));
        $this->assertFalse($read->hasScope('entries.read'));
    }

    public function testAnEmptyModelListReadsNothing(): void
    {
        $caller = new KeyCaller([], ['content.read'], [1, 2]);

        $this->assertFalse($caller->canRead(1));
        $this->assertSame([1, 2], $caller->hiddenIds());
    }
}
