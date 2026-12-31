<?php

declare(strict_types=1);

namespace Papier\Objects;

/**
 * PDF String object (ISO 32000-1 §7.3.4).
 *
 * Supports both literal strings `(…)` and hexadecimal strings `<…>`.
 *
 * The constructor, {@see self::literal()} and {@see self::hex()} take the bytes
 * of the string as they are: use them for byte strings such as dates,
 * destination names or a default-appearance string.  Text that a person reads
 * or types has to be a *text string* (§7.9.2.2), which is what
 * {@see self::text()} builds from UTF-8.
 */
final class PdfString extends PdfObject
{
    public function __construct(
        private readonly string $value,
        private readonly bool   $hex = false,
    ) {}

    /** Create a literal string. */
    public static function literal(string $value): self
    {
        return new self($value, false);
    }

    /** Create a hexadecimal string. */
    public static function hex(string $value): self
    {
        return new self($value, true);
    }

    /**
     * Create a text string (§7.9.2.2) from UTF-8 text.
     *
     * Use this for everything a person reads or types: titles, author names,
     * field names and values, file names, annotation contents.  Passing UTF-8
     * to the constructor instead writes the UTF-8 bytes as they are, which a
     * reader then decodes as PDFDocEncoding: `é` shows as `Ã©`.
     *
     * Text made only of printable ASCII, tabs and line breaks is written as it
     * is — that is already its PDFDocEncoding form.  Any other text is written
     * as UTF-16BE with a byte order mark.
     *
     * A value that is not valid UTF-8 is kept byte for byte, so a string that
     * is already encoded for PDF (UTF-16BE with its byte order mark, or
     * PDFDocEncoding) goes through unchanged.
     *
     * @param string $utf8Value  The text, in UTF-8.
     */
    public static function text(string $utf8Value): self
    {
        if (preg_match('/^[\x09\x0A\x0D\x20-\x7E]*$/D', $utf8Value) === 1
            || !mb_check_encoding($utf8Value, 'UTF-8')) {
            return new self($utf8Value, false);
        }
        $utf16be = "\xFE\xFF" . mb_convert_encoding($utf8Value, 'UTF-16BE', 'UTF-8');
        return new self($utf16be, false);
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function isHex(): bool
    {
        return $this->hex;
    }

    public function toString(): string
    {
        if ($this->hex) {
            return '<' . bin2hex($this->value) . '>';
        }

        // Escape special characters inside a literal string.
        $escaped = '';
        $len     = strlen($this->value);
        for ($i = 0; $i < $len; $i++) {
            $c   = $this->value[$i];
            $ord = ord($c);
            $escaped .= match ($c) {
                '('    => '\\(',
                ')'    => '\\)',
                '\\'   => '\\\\',
                "\r"   => '\\r',
                "\n"   => '\\n',
                "\t"   => '\\t',
                "\x08" => '\\b',
                "\x0C" => '\\f',
                default => ($ord < 0x20 || $ord > 0x7E) ? sprintf('\\%03o', $ord) : $c,
            };
        }
        return "($escaped)";
    }
}
