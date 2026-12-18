<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A DESIGN.md may name its tokens with numbers, as the steps of a colour scale (50, 900) or of a spacing scale. PHP
 * keeps such a name as a number: the design is read like any other.
 */
final class DesignNumericTokenNamesTest extends TestCase
{
    private const FRONT = "---\nname: Numbers\ncolors:\n  50: \"#f8fafc\"\n  900: \"#0f172a\"\n  primary: \"#2563eb\"\ntypography:\n  1:\n    fontFamily: Inter\n    fontSize: 16px\n    fontWeight: 700\n  body:\n    fontFamily: Georgia\nspacing:\n  1: 4px\n  2: 8px\nrounded:\n  0: 0px\n  md: 8px\n---\n";

    private const PROSE = "# Design\n\n## Colors\n\n**50** (#F8FAFC) and **900** (#0F172A) and **Brand** (#2563EB)\n\n## Typography\n\n- **1**: 72px extra-bold\n- **2**: 16px regular\n- **Body**: Georgia, serif\n\n## Shadows\n\n- **1**: 0 4px 12px 900 at 20%\n- **card**: 0 2px 6px black at 10%\n";

    public function testTokensNamedWithNumbersInTheFrontMatterAreRead(): void
    {
        $r = $this->read(self::FRONT . "# Design\n");

        self::assertSame('', $r['error']);
        self::assertSame('--nd-accent:#2563eb;--nd-font-body:Georgia;--nd-radius:8px;--nd-space:4px;', $r['vars']);
        self::assertSame(['50', '900', 'primary'], $r['palette']);
        self::assertSame(['50' => '#f8fafc', '900' => '#0f172a', 'primary' => '#2563eb'], $r['contract_colors']);
    }

    public function testTokensNamedWithNumbersInTheProseAreRead(): void
    {
        $r = $this->read(self::PROSE);

        self::assertSame('', $r['error']);
        self::assertSame(['50', '900', 'Brand'], $r['palette']);
        self::assertSame(['1', '2', 'heading', 'body'], $r['prose_typography']);
        self::assertSame(['card' => '0 2px 6px rgba(0, 0, 0, 0.1)'], $r['shadows']);
        self::assertStringContainsString('--nd-accent:#2563EB;', $r['vars']);
    }

    public function testBothTogetherAreRead(): void
    {
        self::assertSame('', $this->read(self::FRONT . self::PROSE)['error']);
    }

    /** @return array<string, mixed> */
    private function read(string $body): array
    {
        $root = dirname(__DIR__, levels: 2);
        $script = <<<'PHP'
            define('ABSPATH', '/');
            function __(string $text, string $domain = 'default'): string { return $text; }
            function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
            function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
            function wp_strip_all_tags(string $text): string { return trim(strip_tags($text)); }
            function sanitize_title(string $text): string { return strtolower($text); }

            foreach (['parser', 'tokens', 'preflight', 'markdown', 'contract'] as $file) {
                require $argv[1] . '/includes/design/' . $file . '.php';
            }

            $content = (string) file_get_contents($argv[2]);
            $names = static fn(array $map): array => array_map('strval', array_keys($map));
            try {
                $tokens = \Novamira\Design\Tokens\extract($content);
                $palette = \Novamira\Design\Tokens\palette($content);
                $inspection = \Novamira\Design\Contract\inspect($content);
                echo json_encode([
                    'error' => '',
                    'vars' => \Novamira\Design\Tokens\css_vars_string($tokens),
                    'palette' => $names($palette),
                    'prose_typography' => $names(\Novamira\Design\Tokens\prose_typography($content)),
                    'shadows' => array_map(
                        static fn(array $shadow): string => $shadow['css'],
                        \Novamira\Design\Tokens\prose_shadows($content, $palette),
                    ),
                    'contract_colors' => $inspection['tokens']['colors'],
                ]);
            } catch (\Throwable $e) {
                echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()]);
            }
            PHP;
        $document = tempnam(sys_get_temp_dir(), 'design-md-');
        self::assertIsString($document);
        file_put_contents($document, $body);
        $command = sprintf(
            '%s -r %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($script),
            escapeshellarg($root),
            escapeshellarg($document),
        );
        $output = (string) shell_exec($command);
        unlink($document);
        $result = json_decode($output, associative: true);
        self::assertIsArray($result, $output);

        return $result;
    }
}
