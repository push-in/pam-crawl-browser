<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser\Tests\Unit;

use Pam\Crawl\Browser\Scripts;
use PHPUnit\Framework\TestCase;

final class ScriptsTest extends TestCase
{
    public function testWaitKindFollowsSmartWait(): void
    {
        self::assertSame(['css', '#app .item'], Scripts::waitKind(' css: #app .item'));
        self::assertSame(['js', '() => window.ready'], Scripts::waitKind('js:() => window.ready'));
        self::assertSame(['js', '() => document.title'], Scripts::waitKind('() => document.title'));
        self::assertSame(['js', 'function () { return 1 }'], Scripts::waitKind('function () { return 1 }'));
        self::assertSame(['auto', 'main h1'], Scripts::waitKind('main h1'));
    }

    public function testSnippetsAreBundled(): void
    {
        foreach (['remove_overlay_elements', 'remove_consent_popups', 'update_image_dimensions'] as $name) {
            self::assertStringStartsWith('(', Scripts::invoke($name));
            self::assertStringEndsWith(')()', Scripts::invoke($name));
        }
        self::assertStringContainsString('serialize(document.documentElement)', Scripts::flattenShadowDom());
    }

    public function testUserScriptAndSelectorsAreSafelyEmbedded(): void
    {
        self::assertStringContainsString("return document.title\n", Scripts::userScript('return document.title'));
        self::assertStringContainsString('document.querySelector("a[title=\"x\"]")', Scripts::cssCondition('a[title="x"]'));
        self::assertStringContainsString('"</script>"', Scripts::setInnerHtml('#l', '</script>'));
    }
}
