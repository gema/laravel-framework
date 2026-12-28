<?php

namespace GemaDigital\Logging;

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Takes personal data and secrets out of a text before it leaves the site. It knows them by their shape, or by the name
 * next to them: someone's name in the middle of a sentence stays.
 */
class Scrubber
{
    /**
     * How much of a text is read. Only its first 2000 characters are sent, or fewer.
     */
    private const MAX_BYTES = 10_000;

    /**
     * Keys whose values are never sent, in lower case and with their words apart.
     */
    private const PRIVATE_KEYS = '/(?:^|[^a-z])(?:[a-z]*(?:password|passwd|secret|token|credential|mail|phone)|(?:first|last|full|user|sur|nick)?name|pass|passphrase|senha|palavras?[^a-z]?passe|pwd|pin|otp|key|apikey|auth|authorization|bearer|cookie|session|signature|csrf|jwt|card|cvv|cvc|iban|nif|nipc|contribuinte|vat|ssn|passport|user|userid|telefone|telemovel|mobile|address|morada|birth|birthday|birthdate|nascimento|nome|apelido|ip)s?(?:[^a-z]|$)/';

    /**
     * What gives itself away by its shape.
     */
    private const PATTERNS = [
        // user:password@ in a URL, and its query
        '#(?<=://)[^/\s@]+@#' => '***@',
        '#(https?://[^\s?"\'<>]+)\?[^\s"\'<>]+#i' => '$1?***',
        // Secrets by name, as in "token: abc" or "Authorization: Bearer abc", but not in "(using password: YES)"
        '/\bBearer\s+[\w.~+\/=-]+/' => 'Bearer ***',
        '/\b((?:[\w-]{0,40}(?:password|passwd|pwd|secret|token|api[_-]?key|access[_-]?key)|(?:[\w-]{0,40}[_-])?(?:senha|palavras?[ _-]?passe))["\']?\s*[:=]\s*|authorization["\']?\s*[:=]\s*(?:\w+\s+(?=\S))?)(?!\*|(?:YES|NO)\))[^\s,;]+/i' => '$1***',
        // Emails, also encoded in a URL
        '/[^\s@<>"\'(),:;=&?\/\[\]{}*]{1,64}(?:@|%40)[\p{L}\p{N}.-]+\.\p{L}{2,}/u' => '***',
        // Keys of known services: Stripe, GitHub, GitLab, Slack, AWS, Google, OpenAI, Anthropic and SendGrid
        '/(?<![\w-])(?:(?:(?:[spr]k_(?:live|test)|whsec|gh[oprsu]|github_pat)_|(?:glpat|xox[a-z])-|AIza)[\w-]{8,}|A[KS]IA[A-Z0-9]{16}|(?:sk-|SG\.)[\w.-]{16,})/' => '***',
        // Tokens and hashes: long, with digits among the letters. After a \ it's the name of a class
        '/(?<![\w\\\\-])(?=[\w-]*\d[a-z]+\d)[\w-]{20,}/i' => '***',
        '/\b(?!127\.)\d{1,3}(?:\.\d{1,3}){3}\b/' => '***',
        // Phones, tax and card numbers, also in groups; not dates, nor the sizes in "out of memory"
        '/(?<!\d)(?!\d{4}-\d\d-\d\d|\d\d[.-]\d\d[.-]\d{4})\+?\d(?:[ .()-]{0,2}\d){8,}+(?! bytes)/' => '***',
    ];

    /**
     * A value in JSON, a query string or PHP's dumps, with all that is inside its brackets. What has no end goes up to
     * the text's, which may have been cut.
     */
    private const VALUE = <<<'REGEX'
        (?(DEFINE)
            (?<value> (?<=\]\ =>\ )(?&printed) | (?&type)?(?&nested) | (?&quoted) | [^\s,;&)}\]]+ )
            # In print_r() a text has no quotes, and goes up to the end of the line
            (?<printed> (?i:array|[\w\\]+\ object)\s*(?&nested) | \N+ )
            (?<type> (?i:\(object\)\s*)?(?i:array)\s* | [\w\\]+::__set_state )
            (?<nested> \{(?:(?&inside)|[)\]])*+(?:\}|\z) | \[(?:(?&inside)|[)}])*+(?:\]|\z) | \((?:(?&inside)|[\]}])*+(?:\)|\z) )
            (?<inside> [^\\"'{}()\[\]]++ | (?&quoted) | \\. | (?&nested) )
            (?<quoted> \\+".*?(?:\\+"|\z) | "(?:[^"\\]++|\\.)*+(?:"|\z) | '(?:[^'\\]++|\\.)*+(?:'|\z) )
        )
        REGEX;

    /**
     * A text without what is private in it, and with the paths from the app's folder on.
     */
    public static function text(string $text, int $max): string
    {
        $text = mb_scrub(mb_strcut($text, 0, self::MAX_BYTES));

        // A stack trace has the functions' arguments
        $text = self::fields(self::replace('/\R(?:Stack trace:|#0 ).*/s', '', self::path($text)));

        if (str_contains($text, 'SQLSTATE[')) {
            $text = self::databaseMessage($text);
        }

        foreach (self::PATTERNS as $pattern => $replacement) {
            $text = self::replace($pattern, $replacement, $text);
        }

        return mb_substr(trim($text), 0, $max);
    }

    /**
     * Whether what is under a key stays on the site, as with firstName, user_id, X-Api-Key or DB_PASSWORD.
     */
    public static function isPrivate(string $key): bool
    {
        // Str::snake() would take the letters of the ones in capitals for words
        $words = preg_replace('/(?<=[a-z\d])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', Str::ascii($key)) ?? $key;

        return preg_match(self::PRIVATE_KEYS, strtolower($words)) !== 0;
    }

    /**
     * Paths from the app's folder on. With zero-downtime deploys each release has a folder of its own, and storage
     * stays outside them.
     */
    public static function path(string $text): string
    {
        // The path of a closure that was serialized, such as the one of a cached route, is its whole code
        $closure = 'laravel-serializable-closure';
        $text = preg_replace(["#(?<=\{closure:)$closure://.*(?=:\d+\})#s", "#$closure://(?:.*(?= on line \d)|.*)#s"], $closure, $text) ?? $closure;

        $base = base_path();
        $site = preg_replace('#[/\\\\]releases[/\\\\][^/\\\\]+$#', '', $base) ?? $base;
        $release = $site === $base ? '' : '(?:/releases/[^/\s]+|/current)?';

        return preg_replace('#'.preg_quote($site, '#').$release.'[/\\\\]#', '', $text) ?? $text;
    }

    /**
     * The message of a failed query with its placeholders, as Laravel's has the values, the host and the database.
     */
    public static function query(QueryException $exception): string
    {
        $value = "'(?:[^'\\\\]++|\\\\.|'')*+(?:'|\\z)";

        // In MySQL a value can also be in double quotes, which the others have around the names of tables and columns
        if (in_array(config('database.connections.'.$exception->getConnectionName().'.driver'), ['mysql', 'mariadb'], true)) {
            $value .= '|'.str_replace("'", '"', $value);
        }

        $sql = self::replace("/$value/s", '***', mb_strcut($exception->getSql(), 0, self::MAX_BYTES));

        return self::databaseMessage($exception->getPrevious()?->getMessage() ?? '').' ('.str_replace(['`', '"'], '', $sql).')';
    }

    /**
     * What a database answered, with the names of columns, keys and tables but none of the values it quotes.
     */
    private static function databaseMessage(string $message): string
    {
        // Laravel's query, in a message made from another's, and the rows and queries of PostgreSQL's other lines
        $message = self::replace('/\s*(?:\((?:Connection|SQL): |\R(?:DETAIL|HINT|LINE \d+|QUERY|CONTEXT):).*/s', '', $message);

        // MySQL: the database before a table, and values with quotes of their own
        $message = self::replace('/`[^`]+`\.(?=`)/', '', $message);
        $message = self::replace('/(Duplicate entry|value:) \'.*\'(?= for )/s', "$1 '***'", $message);
        $message = self::replace('/(getaddrinfo for|server at) [^\s,]+/', '$1 ***', $message);

        return preg_replace_callback(
            '/(\b(?:column|constraint|drop|field|function|in|index|key|relation|table)(?: name)?\s+)?(?<!\w)(["\'])(.*?)\2(?!\w)/is',
            fn (array $match): string => $match[1].$match[2].($match[1] !== '' ? Str::afterLast($match[3], '.') : '***').$match[2],
            $message,
        ) ?? '***';
    }

    /**
     * Hides the values under private keys in JSON, query strings and PHP's dumps, also in one inside another.
     */
    private static function fields(string $text): string
    {
        preg_match_all('/[\w.-]{1,60}(?=(?:\\\\*["\']|\])?\s*(?:=>|[:=]))/u', $text, $keys);
        $private = array_filter(array_unique($keys[0]), self::isPrivate(...));

        if ($private === []) {
            return $text;
        }

        $key = '(?<![\w.-])(?:'.implode('|', array_map(fn (string $key): string => preg_quote($key, '/'), $private)).')';
        // Not in "name: value", which can be a sentence: the key has quotes or brackets, or an = after it, or the value has quotes
        $separator = '(?:(?:\\\\*["\']|(?::[\w\\\\:]+)?\])\s*(?:=>|[:=])\s*|=|\s*(?:=>|[:=])\s*(?=\\\\*["\']))';

        return self::replace('/'.self::VALUE."$key$separator\\K(?&value)/sux", '***', $text);
    }

    /**
     * Without the text rather than with what is private in it, when it can't be searched.
     */
    private static function replace(string $pattern, string $replacement, string $text): string
    {
        return preg_replace($pattern, $replacement, $text) ?? '***';
    }
}
