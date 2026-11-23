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

/** A locale in which the byte 0xE9 is a letter to `ctype_alpha()`, or null when the system has none. */
function latin1_locale(): ?string
{
    $previous = (string) setlocale(LC_CTYPE, '0');
    $found = null;
    foreach (['en_US.ISO8859-1', 'en_GB.ISO8859-1', 'de_DE.ISO8859-1', 'en_US.ISO-8859-1', 'de_DE.ISO-8859-1', 'en_US.iso88591', 'de_DE'] as $locale) {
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
    $locale = latin1_locale();
    if ($locale === null) {
        $this->markTestSkipped('no single-byte Latin-1 locale on this system');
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
