<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Security\SchemaSanitizer;

/**
 * Covers the DOMPurify-like KEEP_CONTENT semantics of the HTML sanitizers: unknown elements are
 * unwrapped (children kept and sanitized), dangerous containers are dropped with their subtree.
 */
final class HtmlSanitizerKeepContentTest extends TestCase
{
    #[Test]
    public function unknownTagIsUnwrappedAndItsTextKept(): void
    {
        $sanitizer = new SchemaSanitizer();

        self::assertSame('<p>Hello world</p>', $sanitizer->sanitizeBlockHtml('<p>Hello <font color="red">world</font></p>'));
        self::assertSame('<div>Hello <strong>world</strong></div>', $sanitizer->sanitizeBlockHtml('<div>Hello <section><strong>world</strong></section></div>'));
        self::assertSame('Hello big world', $sanitizer->sanitizeInlineHtml('Hello <mark>big</mark> world'));
        self::assertSame('Hello <b>big</b> world', $sanitizer->sanitizeInlineHtml('Hello <mark><b>big</b></mark> world'));
    }

    #[Test]
    public function codeElementIsAllowedWithoutAttributes(): void
    {
        $sanitizer = new SchemaSanitizer();

        self::assertSame('<p><code>{page_title}</code></p>', $sanitizer->sanitizeBlockHtml('<p><code>{page_title}</code></p>'));
        self::assertSame('<code>{page_title}</code>', $sanitizer->sanitizeInlineHtml('<code class="x" onclick="evil()" style="color:red">{page_title}</code>'));
    }

    #[Test]
    public function dangerousElementsAreDroppedWithTheirSubtree(): void
    {
        $sanitizer = new SchemaSanitizer();

        self::assertSame('<div>ab</div>', $sanitizer->sanitizeBlockHtml('<div>a<script>x</script>b</div>'));
        self::assertSame('ab', $sanitizer->sanitizeInlineHtml('a<style>body{x:y}</style>b'));
        foreach (['iframe', 'object', 'template', 'noscript', 'svg', 'math', 'textarea', 'select', 'title', 'form', 'button', 'xmp', 'applet'] as $tag) {
            $out = $sanitizer->sanitizeBlockHtml('<p>a<' . $tag . '>SECRET<b>deep</b></' . $tag . '>b</p>');
            self::assertStringNotContainsString('SECRET', $out, $tag);
            self::assertStringNotContainsString('deep', $out, $tag);
            self::assertStringContainsString('a', $out);
        }
    }

    #[Test]
    public function dangerousTagsNestedInsideUnknownTagsAreStillDropped(): void
    {
        $sanitizer = new SchemaSanitizer();

        self::assertSame('<p>keep</p>', $sanitizer->sanitizeBlockHtml('<section><article><p>keep</p><script>alert(1)</script><svg><text>leak</text></svg></article></section>'));
        self::assertSame('okend', $sanitizer->sanitizeInlineHtml('<foo>ok<bar><style>x</style></bar></foo>end'));
        $out = $sanitizer->sanitizeBlockHtml('<foo><a href="javascript:alert(1)" onclick="x()">link</a></foo>');
        self::assertStringNotContainsString('javascript:', $out);
        self::assertStringNotContainsString('onclick', $out);
        self::assertStringContainsString('link', $out);
    }

    #[Test]
    public function attributesAreStillStripped(): void
    {
        $sanitizer = new SchemaSanitizer();

        $out = $sanitizer->sanitizeBlockHtml('<p style="color:red" onclick="x()" id="a" class="ok bad!">t</p>');
        self::assertStringNotContainsString('style', $out);
        self::assertStringNotContainsString('onclick', $out);
        self::assertStringNotContainsString('id=', $out);
        self::assertStringContainsString('t</p>', $out);
        self::assertSame('<p>t</p>', $sanitizer->sanitizeBlockHtml('<p style="color:red" onclick="x()" id="a">t</p>'));
    }

    #[Test]
    public function javascriptHrefsAreNeutralised(): void
    {
        $sanitizer = new SchemaSanitizer();

        foreach (['javascript:alert(1)', ' JaVaScRiPt:alert(1)', 'data:text/html,x', '//evil.example'] as $href) {
            $out = $sanitizer->sanitizeInlineHtml('<a href="' . $href . '">x</a>');
            self::assertStringNotContainsString('href', $out, $href);
            self::assertStringContainsString('>x</a>', $out);
        }
        self::assertStringContainsString('href="https://example.org/a"', $sanitizer->sanitizeInlineHtml('<a href="https://example.org/a">x</a>'));
    }
}
