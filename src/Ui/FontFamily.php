<?php

declare(strict_types=1);

namespace Papier\Ui;

/**
 * A font family: four faces — regular, bold, italic, bold italic — behind one
 * role of a {@see Theme}.
 *
 * A text style names a role, a weight and a slant; the family gives the face.
 * Only the faces that are used are registered with the document, each one
 * once, when a first element asks for it.
 *
 *   $theme->font('body', FontFamily::standard('Helvetica'))
 *         ->font('heading', FontFamily::files(
 *             regular: __DIR__ . '/fonts/Brand-Regular.ttf',
 *             bold:    __DIR__ . '/fonts/Brand-Bold.ttf',
 *         ));
 */
final class FontFamily
{
    /** The faces of the standard families: regular, bold, italic, bold italic. */
    private const STANDARD = [
        'Helvetica' => ['Helvetica', 'Helvetica-Bold', 'Helvetica-Oblique', 'Helvetica-BoldOblique'],
        'Times'     => ['Times-Roman', 'Times-Bold', 'Times-Italic', 'Times-BoldItalic'],
        'Courier'   => ['Courier', 'Courier-Bold', 'Courier-Oblique', 'Courier-BoldOblique'],
    ];

    /**
     * @param string|null                 $standard  Name of a standard family, or null for font files.
     * @param array<string, string>       $files     Face (`regular`, `bold`, `italic`, `boldItalic`) => path.
     */
    private function __construct(
        private readonly ?string $standard,
        private readonly array $files,
        private readonly bool $subset,
    ) {
    }

    /**
     * One of the three standard families: `Helvetica`, `Times` or `Courier`.
     * Nothing is embedded: a standard font is drawn with a font of the reader.
     *
     * @throws \InvalidArgumentException  For any other name.
     */
    public static function standard(string $family): self
    {
        $name = $family === 'Times-Roman' ? 'Times' : $family;
        if (!isset(self::STANDARD[$name])) {
            throw new \InvalidArgumentException(
                "Unknown standard font family \"$family\": expected " . implode(', ', array_keys(self::STANDARD)) . '.'
            );
        }
        return new self($name, [], false);
    }

    /**
     * An embedded family, from its font files (TrueType or OpenType).  A face
     * that is not given falls back on `$regular`.
     *
     * The files are embedded as {@see \Papier\PdfDocument::addFont()} embeds
     * them: as simple fonts, limited to the WinAnsi characters.
     *
     * @param bool $subset  Embed only the glyphs of the WinAnsi range.
     */
    public static function files(
        string $regular,
        ?string $bold = null,
        ?string $italic = null,
        ?string $boldItalic = null,
        bool $subset = true,
    ): self {
        $files = ['regular' => $regular];
        foreach (['bold' => $bold, 'italic' => $italic, 'boldItalic' => $boldItalic] as $face => $path) {
            if ($path !== null) {
                $files[$face] = $path;
            }
        }
        return new self(null, $files, $subset);
    }

    /**
     * The face for a weight and a slant: what to hand to
     * {@see \Papier\PdfDocument::addFont()}.
     *
     * @internal
     *
     * @return array{font: string, subset: bool}  A standard font name or a file path.
     */
    public function face(bool $bold, bool $italic): array
    {
        if ($this->standard !== null) {
            return ['font' => self::STANDARD[$this->standard][($bold ? 1 : 0) + ($italic ? 2 : 0)], 'subset' => false];
        }
        $face = match (true) {
            $bold && $italic => 'boldItalic',
            $bold            => 'bold',
            $italic          => 'italic',
            default          => 'regular',
        };
        return ['font' => $this->files[$face] ?? $this->files['regular'], 'subset' => $this->subset];
    }

    /**
     * The same family with its relative file paths read from $directory.  A
     * path that does not lead to a file from there is left as it is.
     *
     * @internal  Used when a theme is read from a file.
     */
    public function relativeTo(string $directory): self
    {
        if ($this->standard !== null) {
            return $this;
        }
        $files = [];
        foreach ($this->files as $face => $path) {
            $isAbsolute   = str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
            $candidate    = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $path;
            $files[$face] = (!$isAbsolute && is_file($candidate)) ? $candidate : $path;
        }
        return new self(null, $files, $this->subset);
    }

    /**
     * The family as plain data: `['standard' => 'Helvetica']`, or
     * `['files' => ['regular' => …, 'bold' => …], 'subset' => true]`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->standard !== null
            ? ['standard' => $this->standard]
            : ['files' => $this->files, 'subset' => $this->subset];
    }

    /**
     * A family from the data {@see self::toArray()} gives.
     *
     * @param array<string, mixed> $data
     *
     * @throws \InvalidArgumentException  If the data describes no family.
     */
    public static function fromArray(array $data): self
    {
        if (isset($data['standard']) && is_string($data['standard'])) {
            return self::standard($data['standard']);
        }
        $files = $data['files'] ?? null;
        if (!is_array($files) || !isset($files['regular']) || !is_string($files['regular'])) {
            throw new \InvalidArgumentException(
                'A font family is either ["standard" => name] or ["files" => ["regular" => path, …]].'
            );
        }
        $unknown = array_diff(array_keys($files), ['regular', 'bold', 'italic', 'boldItalic']);
        if ($unknown !== []) {
            throw new \InvalidArgumentException(
                'Unknown font face "' . implode('", "', $unknown) . '": expected regular, bold, italic, boldItalic.'
            );
        }
        foreach ($files as $face => $path) {
            if (!is_string($path)) {
                throw new \InvalidArgumentException("The \"$face\" face of a font family must be a file path.");
            }
        }
        return self::files(
            $files['regular'],
            $files['bold'] ?? null,
            $files['italic'] ?? null,
            $files['boldItalic'] ?? null,
            (bool) ($data['subset'] ?? true),
        );
    }
}
