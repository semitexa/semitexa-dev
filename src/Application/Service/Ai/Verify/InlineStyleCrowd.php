<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * Templates whose look is written into their elements, one style="" after
 * another, where a stylesheet of the module belongs.
 *
 * Six templates of one application held 159 of them, 81 on its dashboard
 * (2026-11-08): no class to change, nothing for dark mode to hold on to. The
 * framework's own templates but one hold at most eleven (2026-12-30), which is
 * where the number below comes from. A remark, never a failure: a page may
 * have a reason.
 */
final class InlineStyleCrowd
{
    public const MANY = 12;

    /** A comment, of Twig or of HTML, or a style attribute; a double-quoted one may hold Twig with quotes of its own. */
    private const STYLES = '#\{\#.*?\#\}|<!--.*?-->|(?<![\w-])style\s*=\s*(?:"((?:\{\{.*?\}\}|[^"{]|\{(?!\{))*)"|\'([^\']*)\')#is';

    /**
     * @param list<string> $files relative to the project; those that are no page template are passed over
     * @return array<string, int> file => how many, the most crowded first
     *
     * @throws \RuntimeException a template that is there and cannot be read: nothing is said of it, so it must not pass
     */
    public static function in(string $projectRoot, array $files): array
    {
        $crowded = [];
        foreach ($files as $file) {
            // A mail is styled in its elements: many clients drop a <style> element.
            if (!str_ends_with($file, '.html.twig') || preg_match('#/e?mails?/#i', $file) === 1 || !is_file($projectRoot . '/' . $file)) {
                continue;
            }
            $content = @file_get_contents($projectRoot . '/' . $file);
            if ($content === false) {
                throw new \RuntimeException('cannot read ' . $file);
            }
            preg_match_all(self::STYLES, $content, $found, PREG_SET_ORDER);
            $written = array_filter($found, static function (array $m): bool {
                $style = ($m[1] ?? '') . ($m[2] ?? '');

                // One that prints a value (a width, a colour of the row) cannot be a class.
                return $style !== '' && !str_contains($style, '{{') && !str_contains($style, '{%');
            });
            if (count($written) > self::MANY) {
                $crowded[$file] = count($written);
            }
        }
        arsort($crowded);

        return $crowded;
    }
}
