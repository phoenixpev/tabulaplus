// @vitest-environment node
import { describe, expect, it } from 'vitest'
import {
    isRtlLocale,
    normalizeBcp47Locale,
    primaryLanguageSubtag,
    resolveAiTextDirection,
} from '../../../resources/js/utils/locale'

describe('locale utils', () => {
    it('normalizes valid BCP-47 tags and rejects malformed or injection strings', () => {
        expect(normalizeBcp47Locale('en_us')).toBe('en-US')
        expect(normalizeBcp47Locale('  pt_br  ')).toBe('pt-BR')
        expect(normalizeBcp47Locale('zh_hans_cn')).toBe('zh-Hans-CN')
        expect(normalizeBcp47Locale('ar_sa')).toBe('ar-SA')
        expect(normalizeBcp47Locale('HE')).toBe('he')
        expect(normalizeBcp47Locale('ku_arab_iq')).toBe('ku-Arab-IQ')
        expect(normalizeBcp47Locale('es-419')).toBe('es-419')
        expect(normalizeBcp47Locale('de-CH-1996')).toBe('de-CH-1996')

        expect(normalizeBcp47Locale(null)).toBeNull()
        expect(normalizeBcp47Locale(undefined)).toBeNull()
        expect(normalizeBcp47Locale('')).toBeNull()
        expect(normalizeBcp47Locale('   ')).toBeNull()
        expect(normalizeBcp47Locale('en; DROP TABLE')).toBeNull()
        expect(normalizeBcp47Locale('../ar')).toBeNull()
        expect(normalizeBcp47Locale('ar<script>')).toBeNull()
        expect(normalizeBcp47Locale('en us')).toBeNull()
        expect(normalizeBcp47Locale('english-very-long-invalid-subtag-value')).toBeNull()
        expect(normalizeBcp47Locale('a')).toBeNull()
        expect(normalizeBcp47Locale('abcd')).toBeNull()
    })

    it('extracts lowercase primary language subtag safely', () => {
        expect(primaryLanguageSubtag('en-US')).toBe('en')
        expect(primaryLanguageSubtag('zh_hans_cn')).toBe('zh')
        expect(primaryLanguageSubtag('AR-SA')).toBe('ar')
        expect(primaryLanguageSubtag('ckb')).toBe('ckb')
        expect(primaryLanguageSubtag(null)).toBeNull()
        expect(primaryLanguageSubtag('')).toBeNull()
        expect(primaryLanguageSubtag('bad;locale')).toBeNull()
    })

    it('detects RTL languages and script subtags accurately', () => {
        for (const rtl of ['ar', 'ar-SA', 'ar_eg', 'he', 'he-IL', 'iw', 'fa', 'ur', 'ps', 'yi', 'dv', 'ug', 'ckb', 'ku-Arab', 'az-Arab']) {
            expect(isRtlLocale(rtl)).toBe(true)
        }

        for (const ltr of ['en', 'en-US', 'es', 'fr', 'de', 'ja', 'zh-Hans-CN', 'ar-Latn', 'fa-Latn', null, undefined, '', 'bad!tag']) {
            expect(isRtlLocale(ltr)).toBe(false)
        }
    })

    it('resolves AI text lang and dir with server dir -> locale -> schema fallback precedence', () => {
        expect(resolveAiTextDirection('rtl', 'ar_sa', 'ltr', 'en')).toEqual({
            lang: 'ar-SA',
            dir: 'rtl',
        })

        expect(resolveAiTextDirection('ltr', 'es', 'rtl', 'ar')).toEqual({
            lang: 'es',
            dir: 'ltr',
        })

        expect(resolveAiTextDirection(null, 'he', 'ltr', 'en')).toEqual({
            lang: 'he',
            dir: 'rtl',
        })

        expect(resolveAiTextDirection(undefined, 'fr-FR', 'rtl', 'ar')).toEqual({
            lang: 'fr-FR',
            dir: 'ltr',
        })

        // Matching schema locale preserves schema fallback dir (supports custom server rtl_locales)
        expect(resolveAiTextDirection(undefined, 'sd', 'rtl', 'sd')).toEqual({
            lang: 'sd',
            dir: 'rtl',
        })

        // Malformed response locale is ignored cleanly without injection
        expect(resolveAiTextDirection(null, 'ar<script>', 'ltr', 'en_us')).toEqual({
            lang: 'en-US',
            dir: 'ltr',
        })

        // Invalid schema locale falls back to 'en'
        expect(resolveAiTextDirection(undefined, undefined, 'ltr', 'bad locale')).toEqual({
            lang: 'en',
            dir: 'ltr',
        })
    })
})
