<?php

declare(strict_types=1);

namespace Semitexa\Dev\Tests\Support;

/** Where a class starts git, read from its tokens: a word in a comment is no call, however it is written. */
final class GitCalls
{
    private const array STARTS = ['proc_open', 'popen', 'exec', 'shell_exec', 'system', 'passthru'];

    /** A line of a shell that begins with git, or goes on with it: "git -C …", "git status", "cd … && git log -1". No sentence about git. */
    private const string LINE = '~(?:^|[;&|(]\s*)(?:[\w./-]*/)?git(?: -| [a-z][a-z-]*(?: ?$| [-@%\'"A-Z]))~m';

    /**
     * @return array<string, bool>|null each method that starts a process, and whether InheritedGit::forget() goes before
     *                                  it; none where the call is handed to a runner; null for a class with no call of git
     */
    public static function in(string $code): ?array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $token): bool => !$token->isIgnorable()));
        [$method, $depth, $body, $git, $forgets, $found] = ['', 0, 0, false, false, []];
        foreach ($tokens as $at => $token) {
            $next = $tokens[$at + 1] ?? null;
            if ($token->is(T_FUNCTION) && $body === 0 && $next?->is(T_STRING)) {
                [$method, $forgets] = [$next->text, false];
            }
            if ($token->is(['{', T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;
                $body = $body === 0 && $method !== '' ? $depth : $body;
            }
            if ($token->is('}') && $depth-- === $body) {
                [$method, $body] = ['', 0];
            }
            $before = $tokens[$at - 1] ?? null;
            $git = $git || self::isGit($token, $before, $next);
            if ($token->text === 'InheritedGit' && $next?->is(T_DOUBLE_COLON) && ($tokens[$at + 2]->text ?? '') === 'forget' && ($tokens[$at + 3]->text ?? '') === '(') {
                $forgets = true;
            }
            if (self::isStart($token, $before, $next) && !self::isOfAnotherProgram($tokens, $at)) {
                $found[$method] = ($found[$method] ?? true) && $forgets;
            }
        }

        return $git ? $found : null;
    }

    private static function isStart(\PhpToken $token, ?\PhpToken $before, ?\PhpToken $next): bool
    {
        // A closing ` starts nothing, and what stands before it is the command.
        return $token->is('`')
            ? $next?->is([T_ENCAPSED_AND_WHITESPACE, T_VARIABLE, T_CURLY_OPEN]) === true
            : in_array(ltrim($token->text, '\\'), self::STARTS, true) && $next?->is('(') === true
                && $before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION]) !== true;
    }

    /**
     * `exec('command -v git')`: the whole command stands there, and it is no call of git.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function isOfAnotherProgram(array $tokens, int $at): bool
    {
        $command = $tokens[$at + 2] ?? null;

        return $command?->is(T_CONSTANT_ENCAPSED_STRING) === true
            && ($tokens[$at + 3] ?? null)?->is([')', ',']) === true
            && !self::isGit($command, null, null);
    }

    private static function isGit(\PhpToken $token, ?\PhpToken $before, ?\PhpToken $next): bool
    {
        if (!$token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
            return false;
        }
        $text = $token->is(T_CONSTANT_ENCAPSED_STRING) ? substr($token->text, 1, -1) : $token->text;
        // A command as a list.
        if ($before?->is(['[', ',']) && $next?->is(',') && basename($text) === 'git') {
            return true;
        }

        return preg_match(self::LINE, $text) === 1;
    }
}
