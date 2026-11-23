<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/** Every run the grammar of $language writes for $code, as "kind:hex" joined by spaces. */
function locale_runs(string $language, string $code): string
{
    $collector = new class implements Renderer {
        public string $runs = '';

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->runs .= $kind->value . ':' . bin2hex($text) . ' ';
        }

        public function flush(): string
        {
            return '';
        }
    };
    new LanguageRegistry()->get($language)->tokenize($code, $collector);

    return $collector->runs;
}

/**
 * The locales that may make the byte 0xE9 a letter to `ctype_alpha()`: the single-byte
 * Latin-1 ones, where it is `é`, and the UTF-8 ones, where some C libraries (macOS)
 * classify a lone byte as the code point of the same number.
 */
const LETTER_LOCALES = [
    'en_US.ISO8859-1',
    'en_GB.ISO8859-1',
    'de_DE.ISO8859-1',
    'en_US.ISO-8859-1',
    'de_DE.ISO-8859-1',
    'en_US.iso88591',
    'de_DE',
    'C.UTF-8',
    'en_US.UTF-8',
    'C.utf8',
    'en_US.utf8',
];

/** A locale in which the byte 0xE9 is a letter to `ctype_alpha()`, or null when the system has none. */
function letter_locale(): ?string
{
    $previous = (string) setlocale(LC_CTYPE, '0');
    $found = null;
    foreach (LETTER_LOCALES as $locale) {
        if (setlocale(LC_CTYPE, $locale) === false || ! ctype_alpha("\xe9")) {
            continue;
        }
        $found = $locale;
        break;
    }
    setlocale(LC_CTYPE, $previous);

    return $found;
}

test('a locale that calls a byte of a UTF-8 character a letter changes nothing', function (string $language, string $code) {
    $locale = letter_locale();
    if ($locale === null) {
        $this->markTestSkipped('no locale on this system makes ctype_alpha() accept the byte 0xE9, so the bug cannot be reproduced; tried ' . implode(', ', LETTER_LOCALES));
    }
    $previous = (string) setlocale(LC_CTYPE, '0');
    $plain = locale_runs($language, $code);
    try {
        setlocale(LC_CTYPE, $locale);
        $latin = locale_runs($language, $code);
    } finally {
        setlocale(LC_CTYPE, $previous);
    }

    expect($latin)->toBe($plain);
})->with([
    'powershell: a member, a cmdlet, an operator and a word' => ['powershell', "\$a.\xc3\xa9x = 1\nGet-\xc3\xa9tat\n\$x = a*\xc3\xa9b\n\xc3\xa9-x"],
    'apache: a directive' => ['apache', "\xc3\xa9tat On\n  \xc3\xa9x y\n"],
    'regex: a property escape' => ['regex', "\\p\xc3\xa9x"],
]);
