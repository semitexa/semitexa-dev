<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Verify;

/**
 * How a guest is met at a page only a signed-in person sees, when the check has no account to open it with.
 *
 * Such a page was left out without a word, and an agent whose changed template nobody opened made the page public to
 * see it (tk-guard-page-check-guest-protected). Opened as a guest it has to ask them to sign in: the server sends them
 * to a sign-in page, or refuses them with a page a person can read (the module's error.401, or the framework's own). What it must
 * not give them is the page itself, a bare 401 or a line of the server's code.
 *
 * A pass says nothing of the change, and says so: it credits no changed file.
 */
final class GuestAnswer
{
    /** Refused by design; 403 is what a gate of the project's own may answer. */
    private const REFUSED = [401, 403];

    /**
     * @param array<mixed> $modes what the browser filed (resources/page-check/guest.ts)
     */
    public static function judge(VerificationTarget $target, string $path, array $modes): VerificationResult
    {
        $found = [];
        $missing = [];
        $met = [];
        foreach (PageCheckResult::MODES as $mode) {
            $view = $modes[$mode] ?? null;
            if (!is_array($view) || ($view['status'] ?? null) === 0) {
                $missing[] = is_array($view) ? "could not be reached in {$mode}: " . SignalText::compress(is_string($view['error'] ?? null) ? $view['error'] : 'no response') : "not opened in {$mode}";
                continue;
            }
            $view = self::read($view);
            if ($view === null) {
                $missing[] = "a malformed result in {$mode}";
                continue;
            }
            $met[$mode] = PageAddress::same($path, $view['sent']) ? "HTTP {$view['status']} with a page" : "sent to {$view['sent']}";
            $wrong = self::wrong($path, $view);
            if ($wrong !== null) {
                $found[] = "{$mode}: {$wrong}";
            }
        }
        if ($found !== []) {
            return new VerificationResult($target, VerificationResult::STATUS_FAIL, 1, "{$path} is behind a sign-in, and a guest who opens it is not asked to sign in — " . implode('; ', [...$found, ...$missing])
                . '. Keep the page protected: the way in for a guest is a page named error.401, or a redirect to the sign-in');
        }
        if ($missing !== []) {
            return new VerificationResult($target, VerificationResult::STATUS_INCOMPLETE, 1, "{$path} was NOT checked as a guest: " . implode('; ', $missing));
        }

        return new VerificationResult(PageCheckResult::creditingNothing($target), VerificationResult::STATUS_PASS, 0, sprintf(
            '%s is behind a sign-in, and a guest is met there in light and dark (%s). The change itself was NOT seen: set CMS_E2E_EMAIL and CMS_E2E_PASSWORD to an account of this site, and the check signs in',
            $path,
            implode('; ', array_unique($met)),
        ));
    }

    /**
     * What the browser says of one opening, null when a part of it is missing.
     *
     * @param array<mixed> $view
     * @return array{status: int, ended: int, html: bool, empty: bool, trace: bool, sent: string, landed: string}|null
     */
    private static function read(array $view): ?array
    {
        [$status, $ended, $html, $empty, $trace, $sent, $landed] = array_map(static fn (string $key): mixed => $view[$key] ?? null, ['status', 'ended', 'html', 'empty', 'trace', 'sent', 'landed']);

        return is_int($status) && is_int($ended) && is_bool($html) && is_bool($empty) && is_bool($trace) && is_string($sent) && is_string($landed)
            ? ['status' => $status, 'ended' => $ended, 'html' => $html, 'empty' => $empty, 'trace' => $trace, 'sent' => $sent, 'landed' => $landed]
            : null;
    }

    /**
     * What a guest should not have got, null when they were met as they should be.
     *
     * @param array{status: int, ended: int, html: bool, empty: bool, trace: bool, sent: string, landed: string} $view
     */
    private static function wrong(string $path, array $view): ?string
    {
        $status = $view['status'];
        $sent = PageAddress::same($path, $view['sent']) ? null : $view['sent'];
        // A refusal may send them on by a script of its page: what counts then is where that ended.
        $sentOn = PageAddress::same($view['sent'], $view['landed']) ? null : $view['landed'];

        return match (true) {
            $view['trace'] => "HTTP {$status} that shows a file and a line of the server's code",
            $sent !== null && $status >= 400 => "sent to {$sent}, which answers HTTP {$status}",
            $sent === null && $status < 300 => PageAddress::same($path, $view['landed'])
                ? "HTTP {$status}: they got the page itself"
                : "HTTP {$status}: they got the page, and only its script sent them to {$view['landed']}",
            $sent === null && !in_array($status, self::REFUSED, true) => "HTTP {$status}",
            $view['ended'] < 300 && PageAddress::same($path, $view['landed']) => "HTTP {$status}, whose script brought them to the page itself",
            $view['ended'] >= 400 && ($sent !== null || $sentOn !== null || !in_array($view['ended'], self::REFUSED, true)) => "HTTP {$status}, whose script " . ($sentOn === null ? 'loaded it again' : "sent them to {$sentOn}") . ", which answers HTTP {$view['ended']}",
            !$view['html'] || $view['empty'] => ($sentOn ?? $sent) !== null ? 'sent to ' . ($sentOn ?? $sent) . ', where there is no page to read' : "a bare HTTP {$status}, no page a person can read",
            default => null,
        };
    }
}
