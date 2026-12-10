<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\TotpFortitude;
use PHPUnit\Framework\TestCase;

final class TotpFortitudeTest extends TestCase
{
    public function test_rfc6238_vector_six_digits_and_replay(): void
    {
        // RFC 6238 secret SHA1, expected 94287082 (8 digits), therefore 287082 for 6.
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        self::assertSame('287082', TotpFortitude::code($secret, 1));
        self::assertSame(1, TotpFortitude::compteurValide($secret, '287082', 59, null));
        self::assertNull(TotpFortitude::compteurValide($secret, '287082', 59, 1));
    }

    public function test_generated_secret_is_base32(): void
    {
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/D', TotpFortitude::genererSecret());
    }
}
