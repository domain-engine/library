<?php
declare(strict_types=1);

/**
 * Checks the code conventions of spec/README.md that a code-style fixer cannot: no else / elseif / switch / match,
 * no empty() / assert() / references, no And / Or in method names, no #[\Override] (PHP 8.2), one class per file.
 *
 * Usage: php spec/tools/check-conventions.php [file ...]   (default: every PHP file in src/ and tests/)
 * Exits 1 and lists each violation as file:line when one is found.
 */

$root = dirname(__DIR__, 2);
$files = array_slice($argv, 1);

if ([] === $files) {
    foreach (['src', 'tests'] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ('php' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }
    }
}

$violations = [];
$checked = 0;

foreach ($files as $file) {
    $relative = str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : $file;

    if (!str_starts_with($relative, 'src/') && !str_starts_with($relative, 'tests/')) {
        continue;
    }

    ++$checked;

    foreach (violationsIn((string) file_get_contents($file)) as [$line, $rule]) {
        $violations[] = sprintf('%s:%d  %s', $relative, $line, $rule);
    }
}

sort($violations);
echo implode("\n", $violations), [] === $violations ? '' : "\n";
fwrite(STDERR, sprintf("%d file(s) checked, %d convention violation(s)\n", $checked, count($violations)));
exit([] === $violations ? 0 : 1);

/**
 * @return list<array{int, string}>
 */
function violationsIn(string $code): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($code),
        static fn (PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
    ));
    $violations = [];
    $classes = 0;

    foreach ($tokens as $index => $token) {
        $previous = $tokens[$index - 1] ?? null;
        $next = $tokens[$index + 1] ?? null;
        $rule = ruleBrokenBy($token, $previous, $next);

        if (null !== $rule) {
            $violations[] = [$token->line, $rule];
        }

        if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && !$previous?->is(T_DOUBLE_COLON)
            && !isAnonymousClass($tokens, $index)) {
            ++$classes;
        }
    }

    if ($classes > 1) {
        $violations[] = [1, sprintf('one class per file: %d declared', $classes)];
    }

    return $violations;
}

function ruleBrokenBy(PhpToken $token, ?PhpToken $previous, ?PhpToken $next): ?string
{
    if ($token->is([T_ELSE, T_ELSEIF])) {
        return 'no else / elseif: return early, or set a default and override it';
    }

    if ($token->is(T_SWITCH) || $token->is(T_MATCH)) {
        return 'no switch / match: return early, or look the value up in an array';
    }

    if ($token->is(T_EMPTY)) {
        return 'no empty(): compare with the empty value of the type';
    }

    if ($token->is(T_STRING) && 'assert' === strtolower($token->text) && '(' === $next?->text
        && !$previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION])) {
        return 'no native assert(): throw an exception that explains the problem';
    }

    if (isReference($token, $previous)) {
        return 'no references (&): return the value, or keep shared state in an object';
    }

    if ($token->is(T_STRING) && $previous?->is(T_FUNCTION) && 1 === preg_match('/[a-z0-9](And|Or)[A-Z]/', $token->text)) {
        return sprintf('no And / Or in method names: %s() does two things, or its name joins two', $token->text);
    }

    if ($token->is(T_STRING) && 'Override' === ltrim($token->text, '\\') && $previous?->is(T_ATTRIBUTE)) {
        return 'no #[\Override]: the library supports PHP 8.2';
    }

    if ($token->is(T_NAME_FULLY_QUALIFIED) && '\Override' === $token->text && $previous?->is(T_ATTRIBUTE)) {
        return 'no #[\Override]: the library supports PHP 8.2';
    }

    return null;
}

/**
 * An & that takes a reference rather than a bitwise and: by-reference parameters and closure variables, foreach by
 * reference, =& and functions returning a reference.
 */
function isReference(PhpToken $token, ?PhpToken $previous): bool
{
    if (!$token->is([T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG]) && '&' !== $token->text) {
        return false;
    }

    if (null === $previous) {
        return false;
    }

    return in_array($previous->text, ['(', ',', '=', '=>'], true)
        || $previous->is([T_AS, T_FUNCTION, T_FN])
        || ($previous->is([T_STRING, T_ARRAY, T_CALLABLE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && $token->is(T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG));
}

/**
 * @param list<PhpToken> $tokens
 */
function isAnonymousClass(array $tokens, int $index): bool
{
    $before = $tokens[$index - 1] ?? null;

    if (null === $before) {
        return false;
    }

    if ($before->is(T_NEW)) {
        return true;
    }

    // new #[Attribute] class (): attributes between `new` and `class`
    if (']' === $before->text) {
        for ($at = $index - 1; $at >= 0; --$at) {
            if ($tokens[$at]->is(T_ATTRIBUTE)) {
                return ($tokens[$at - 1] ?? null)?->is(T_NEW) ?? false;
            }
        }
    }

    return false;
}
