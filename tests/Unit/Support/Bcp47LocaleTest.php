<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use Tabula\Support\Bcp47Locale;
use Tabula\Tests\TestCase;

final class Bcp47LocaleTest extends TestCase
{
    /**
     * @return iterable<string, array{0: ?string, 1: ?string}>
     */
    public static function normalizeProvider(): iterable
    {
        yield 'null' => [null, null];
        yield 'empty' => ['', null];
        yield 'whitespace' => ['   ', null];
        yield 'underscore region' => ['en_us', 'en-US'];
        yield 'portuguese brazil' => ['pt_br', 'pt-BR'];
        yield 'script and region' => ['zh_hans_cn', 'zh-Hans-CN'];
        yield 'arabic saudi' => ['ar_sa', 'ar-SA'];
        yield 'hebrew' => ['he', 'he'];
        yield 'three letter language with script' => ['ku_arab_iq', 'ku-Arab-IQ'];
        yield 'numeric region' => ['es_419', 'es-419'];
        yield 'variant subtag' => ['de-ch-1996', 'de-CH-1996'];
        yield 'trimmed' => ["  fr_ca \t", 'fr-CA'];
        yield 'bidi stripped before validate' => ["\u{202E}ar\u{2066}", 'ar'];
        yield 'trailing newline rejected by /D' => ["en\n", null];
        yield 'newline inside rejected' => ["en\nignore", null];
        yield 'sql injection rejected' => ['en; DROP TABLE orders', null];
        yield 'path traversal rejected' => ['../ar', null];
        yield 'xss rejected' => ['ar<script>', null];
        yield 'overlong subtag rejected' => ['english-very-long-invalid-subtag', null];
        yield 'over 35 chars rejected' => ['en-Latn-US-12345678-12345678-12345678', null];
        yield 'single char primary rejected' => ['a', null];
        yield 'numeric primary rejected' => ['12', null];
    }

    #[DataProvider('normalizeProvider')]
    public function test_normalizes_and_rejects_bcp47_tags(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, Bcp47Locale::normalize($input));
    }

    public function test_normalize_list_filters_invalid_and_deduplicates(): void
    {
        $normalized = Bcp47Locale::normalizeList([
            'en_us',
            'EN-US',
            'bad;locale',
            123,
            null,
            ['ar'],
            'zh_hans_cn',
            'ar',
        ]);

        $this->assertSame(['en-US', 'zh-Hans-CN', 'ar'], $normalized);
    }

    public function test_matches_allowlist_follows_rfc4647_basic_filtering(): void
    {
        $this->assertTrue(Bcp47Locale::matchesAllowlist('ja-JP', []));
        $this->assertTrue(Bcp47Locale::matchesAllowlist('ar-SA', ['en', 'ar']));
        $this->assertTrue(Bcp47Locale::matchesAllowlist('ar', ['en', 'ar']));
        $this->assertTrue(Bcp47Locale::matchesAllowlist('pt-BR', ['pt-BR']));
        $this->assertFalse(Bcp47Locale::matchesAllowlist('pt-PT', ['pt-BR']));
        $this->assertFalse(Bcp47Locale::matchesAllowlist('ar', ['ar-SA']));
        $this->assertFalse(Bcp47Locale::matchesAllowlist('de', ['en', 'es', 'ar']));
    }

    public function test_detects_rtl_with_script_precedence_and_config_override(): void
    {
        foreach (['ar', 'ar-SA', 'he', 'he-IL', 'fa', 'ur', 'ku-Arab', 'yi', 'ckb'] as $rtl) {
            $this->assertTrue(Bcp47Locale::isRtl($rtl), "Expected [{$rtl}] to be RTL.");
            $this->assertSame('rtl', Bcp47Locale::direction($rtl));
        }

        foreach (['en', 'es', 'fr', 'de', 'ja', 'zh-Hans-CN', 'ar-Latn', 'he-Latn', 'bad!locale'] as $ltr) {
            $this->assertFalse(Bcp47Locale::isRtl($ltr), "Expected [{$ltr}] to be LTR.");
            $this->assertSame('ltr', Bcp47Locale::direction($ltr));
        }

        $this->assertTrue(Bcp47Locale::isRtl('xy', ['xy']));

        config()->set('tabula.localization.rtl_locales', ['ar', 'zz']);
        $this->assertTrue(Bcp47Locale::isRtl('zz-AA'));
        $this->assertSame('rtl', Bcp47Locale::direction('zz'));
    }

    public function test_strips_unsafe_bidi_overrides_isolates_and_control_bytes(): void
    {
        $dirty = "\x00\x07Hello\u{202A}\u{202B}\u{202C}\u{202D}\u{202E} \u{2066}أظهر\u{2067}\u{2068}\u{2069} שלום 保留中 Muéstrame\n\tOK\x7F";
        $clean = Bcp47Locale::stripUnsafeBidiAndControl($dirty);

        $this->assertSame("Hello أظهر שלום 保留中 Muéstrame\n\tOK", $clean);
    }
}
