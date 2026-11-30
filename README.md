# php-idn-tools

Dependency-free internationalised domain names (IDN) for PHP — convert
between Unicode domains (`münchen.de`) and their ASCII Punycode form
(`xn--mnchen-3ya.de`). No `ext-intl`, no `mbstring`: UTF-8 is handled byte
by byte, so this runs on any PHP 7.4+ install.

## Features

- `IdnTools::toAscii()` / `toUnicode()` — whole-domain conversion.
- `IdnTools::punycodeEncode()` / `punycodeDecode()` — single-label
  Punycode (RFC 3492), from-scratch implementation.
- `IdnTools::isIdn()` — true for non-ASCII domains and `xn--` labels.
- **Strict validation** — empty labels, labels over 63 chars, domains over
  253 chars, invalid UTF-8 and malformed `xn--` labels throw
  `InvalidArgumentException` instead of silently mangling the domain.
  `toUnicode()` round-trip-checks every decoded label.
- **Correct edge cases** — labels with no Punycode delimiter (`☃` →
  `xn--n3h`) decode properly; overlong UTF-8 and surrogates are rejected.

## Usage

```php
require 'src/IdnTools.php';

use Azanumer\IdnTools\IdnTools;

IdnTools::toAscii('münchen.de');      // xn--mnchen-3ya.de
IdnTools::toUnicode('xn--mnchen-3ya.de'); // münchen.de
IdnTools::toAscii('☃.example');       // xn--n3h.example
IdnTools::isIdn('example.com');       // false
IdnTools::punycodeEncode('bücher');   // bcher-kva
```

See [examples/idn-example.php](examples/idn-example.php) for a runnable demo.

## Requirements

- PHP 7.4+ (no extensions required)

## License

MIT — see [LICENSE](LICENSE).
