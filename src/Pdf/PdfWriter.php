<?php

declare(strict_types=1);

namespace SmoothEntree\Pdf;

/**
 * Een kleine PDF-schrijver: pagina's, tekst, rechthoeken en een JPEG.
 *
 * Genoeg voor een kaartje, en bewust niet meer. Een bibliotheek als TCPDF of
 * Dompdf is tien tot twintig keer zo groot als de hele plugin, voor een
 * pagina met een titel, een datum en een QR-code.
 *
 * Tekst gebruikt de standaardletters die elke PDF-lezer al heeft (Helvetica
 * en Courier), dus er hoeft geen lettertype in het bestand. De keerzijde: die
 * kennen alleen de tekens van Windows-1252, het West-Europese alfabet. Wat
 * daarbuiten valt (een Poolse ł, een Turkse ş) wordt de letter zonder teken,
 * en wat geen Latijnse letter is wordt een vraagteken. Zie latin().
 *
 * Coordinaten zijn in punten (1/72 inch) met de oorsprong linksboven, zoals
 * je een pagina leest; de omrekening naar PDF, waar y onderaan begint,
 * gebeurt hier.
 */
final class PdfWriter
{
    public const A4_WIDTH = 595.28;
    public const A4_HEIGHT = 841.89;

    private const FONTS = [
        'regular' => 'Helvetica',
        'bold' => 'Helvetica-Bold',
        'mono' => 'Courier-Bold',
    ];

    /** @var array<int, string> inhoud per pagina */
    private array $pages = [];

    /** @var array<string, array{data:string, width:int, height:int}> */
    private array $images = [];

    public function __construct(
        private readonly float $width = self::A4_WIDTH,
        private readonly float $height = self::A4_HEIGHT,
    ) {
    }

    public function addPage(): int
    {
        $this->pages[] = '';

        return count($this->pages) - 1;
    }

    /**
     * @param array{0:float,1:float,2:float} $rgb kleur van 0 tot 1
     * @param string $align left, center of right ten opzichte van $x
     */
    public function text(int $page, float $x, float $y, string $text, float $size, string $font = 'regular', array $rgb = [0, 0, 0], string $align = 'left', float $spacing = 0.0): void
    {
        $encoded = self::latin($text);

        if ('' === $encoded) {
            return;
        }

        $width = self::width($encoded, $size, $font) + $spacing * max(0, strlen($encoded) - 1);

        if ('center' === $align) {
            $x -= $width / 2;
        } elseif ('right' === $align) {
            $x -= $width;
        }

        $this->pages[$page] .= sprintf(
            "BT %s rg /%s %s Tf %s Tc %s %s Td (%s) Tj ET\n",
            self::rgb($rgb),
            self::fontKey($font),
            self::num($size),
            self::num($spacing),
            self::num($x),
            self::num($this->height - $y),
            self::escape($encoded)
        );
    }

    /**
     * Tekst over meerdere regels binnen een breedte. Geeft de y onder de
     * laatste regel terug, zodat het volgende blok daar verder kan.
     *
     * @param array{0:float,1:float,2:float} $rgb
     */
    public function paragraph(int $page, float $x, float $y, float $maxWidth, string $text, float $size, string $font = 'regular', array $rgb = [0, 0, 0], string $align = 'left', float $leading = 1.35): float
    {
        foreach (preg_split('/\R/u', $text) ?: [] as $block) {
            $line = '';

            foreach (preg_split('/\s+/u', trim($block)) ?: [] as $word) {
                if ('' === $word) {
                    continue;
                }

                $candidate = '' === $line ? $word : $line . ' ' . $word;

                if ('' !== $line && self::width(self::latin($candidate), $size, $font) > $maxWidth) {
                    $this->text($page, 'center' === $align ? $x + $maxWidth / 2 : $x, $y, $line, $size, $font, $rgb, $align);
                    $y += $size * $leading;
                    $line = $word;
                } else {
                    $line = $candidate;
                }
            }

            if ('' !== $line) {
                $this->text($page, 'center' === $align ? $x + $maxWidth / 2 : $x, $y, $line, $size, $font, $rgb, $align);
            }

            $y += $size * $leading;
        }

        return $y;
    }

    /** @param array{0:float,1:float,2:float} $rgb */
    public function rect(int $page, float $x, float $y, float $w, float $h, array $rgb): void
    {
        $this->pages[$page] .= sprintf(
            "%s rg %s %s %s %s re f\n",
            self::rgb($rgb),
            self::num($x),
            self::num($this->height - $y - $h),
            self::num($w),
            self::num($h)
        );
    }

    /**
     * Een rand om een vlak, met afgeronde hoeken.
     *
     * @param array{0:float,1:float,2:float} $rgb
     */
    public function roundedBorder(int $page, float $x, float $y, float $w, float $h, float $r, array $rgb, float $lineWidth = 1.0, bool $dashed = false): void
    {
        $k = 0.5523 * $r;
        $top = $this->height - $y;
        $bottom = $top - $h;

        $path = sprintf('%s %s m ', self::num($x + $r), self::num($top))
            . sprintf('%s %s l ', self::num($x + $w - $r), self::num($top))
            . sprintf('%s %s %s %s %s %s c ', self::num($x + $w - $r + $k), self::num($top), self::num($x + $w), self::num($top - $r + $k), self::num($x + $w), self::num($top - $r))
            . sprintf('%s %s l ', self::num($x + $w), self::num($bottom + $r))
            . sprintf('%s %s %s %s %s %s c ', self::num($x + $w), self::num($bottom + $r - $k), self::num($x + $w - $r + $k), self::num($bottom), self::num($x + $w - $r), self::num($bottom))
            . sprintf('%s %s l ', self::num($x + $r), self::num($bottom))
            . sprintf('%s %s %s %s %s %s c ', self::num($x + $r - $k), self::num($bottom), self::num($x), self::num($bottom + $r - $k), self::num($x), self::num($bottom + $r))
            . sprintf('%s %s l ', self::num($x), self::num($top - $r))
            . sprintf('%s %s %s %s %s %s c ', self::num($x), self::num($top - $r + $k), self::num($x + $r - $k), self::num($top), self::num($x + $r), self::num($top));

        $this->pages[$page] .= sprintf(
            "q %s RG %s w %s %sS Q\n",
            self::rgb($rgb),
            self::num($lineWidth),
            $dashed ? '[4 3] 0 d' : '[] 0 d',
            $path
        );
    }

    /**
     * Een JPEG, zoals hij is: PDF kan JPEG zonder omzetten bevatten.
     * Geeft false terug als het geen bruikbare JPEG is.
     */
    public function jpeg(int $page, string $jpegData, float $x, float $y, float $w, float $h): bool
    {
        $info = getimagesizefromstring($jpegData);

        if (false === $info || IMAGETYPE_JPEG !== ($info[2] ?? null) || 3 !== ($info['channels'] ?? 3)) {
            return false;
        }

        $name = 'Im' . (count($this->images) + 1);
        $this->images[$name] = ['data' => $jpegData, 'width' => (int) $info[0], 'height' => (int) $info[1]];

        $this->pages[$page] .= sprintf(
            "q %s 0 0 %s %s %s cm /%s Do Q\n",
            self::num($w),
            self::num($h),
            self::num($x),
            self::num($this->height - $y - $h),
            $name
        );

        return true;
    }

    /**
     * Een QR-code als vlakjes. Scherp op elk formaat en zonder GD of
     * Imagick, die voor een PNG nodig zouden zijn.
     *
     * @param array<int, array<int, bool>> $matrix true is een donker vakje
     */
    public function qr(int $page, array $matrix, float $x, float $y, float $size): void
    {
        $count = count($matrix);

        if (0 === $count) {
            return;
        }

        $module = $size / $count;
        $ops = "0 0 0 rg\n";

        foreach ($matrix as $row => $cells) {
            $run = -1;

            // Aaneengesloten donkere vakjes in een rij worden een rechthoek:
            // dat scheelt bytes en voorkomt haarlijntjes tussen vakjes.
            foreach (array_values($cells) as $col => $dark) {
                if ($dark && $run < 0) {
                    $run = $col;
                }

                if ((! $dark || $col === $count - 1) && $run >= 0) {
                    $end = $dark ? $col + 1 : $col;
                    $ops .= sprintf(
                        "%s %s %s %s re\n",
                        self::num($x + $run * $module),
                        self::num($this->height - $y - ($row + 1) * $module),
                        self::num(($end - $run) * $module),
                        self::num($module)
                    );
                    $run = -1;
                }
            }
        }

        $this->pages[$page] .= $ops . "f\n";
    }

    public function output(): string
    {
        $objects = [];
        $add = static function (string $body) use (&$objects): int {
            $objects[] = $body;

            return count($objects);
        };

        $catalog = $add('');
        $pagesId = $add('');

        $fontIds = [];
        foreach (self::FONTS as $key => $base) {
            $fontIds[$key] = $add(sprintf('<< /Type /Font /Subtype /Type1 /BaseFont /%s /Encoding /WinAnsiEncoding >>', $base));
        }

        $imageIds = [];
        foreach ($this->images as $name => $image) {
            $imageIds[$name] = $add(
                sprintf(
                    "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                    $image['width'],
                    $image['height'],
                    strlen($image['data']),
                    $image['data']
                )
            );
        }

        $fontDict = '';
        foreach ($fontIds as $key => $id) {
            $fontDict .= sprintf('/%s %d 0 R ', self::fontKey($key), $id);
        }

        $xobjectDict = '';
        foreach ($imageIds as $name => $id) {
            $xobjectDict .= sprintf('/%s %d 0 R ', $name, $id);
        }

        $resources = '<< /Font << ' . $fontDict . '>>' . ('' !== $xobjectDict ? ' /XObject << ' . $xobjectDict . '>>' : '') . ' >>';

        $kids = [];
        foreach ($this->pages as $content) {
            $stream = function_exists('gzcompress') ? gzcompress($content, 6) : false;
            $contentId = false !== $stream
                ? $add(sprintf("<< /Length %d /Filter /FlateDecode >>\nstream\n%s\nendstream", strlen($stream), $stream))
                : $add(sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($content), $content));

            $kids[] = $add(
                sprintf(
                    '<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %s %s] /Resources %s /Contents %d 0 R >>',
                    $pagesId,
                    self::num($this->width),
                    self::num($this->height),
                    $resources,
                    $contentId
                )
            );
        }

        $objects[$catalog - 1] = sprintf('<< /Type /Catalog /Pages %d 0 R >>', $pagesId);
        $objects[$pagesId - 1] = sprintf(
            '<< /Type /Pages /Kids [%s] /Count %d >>',
            implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $kids)),
            count($kids)
        );

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $index => $body) {
            $offsets[$index + 1] = strlen($pdf);
            $pdf .= sprintf("%d 0 obj\n%s\nendobj\n", $index + 1, $body);
        }

        $xref = strlen($pdf);
        $pdf .= sprintf("xref\n0 %d\n0000000000 65535 f \n", count($objects) + 1);

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= sprintf("trailer\n<< /Size %d /Root %d 0 R >>\nstartxref\n%d\n%%%%EOF\n", count($objects) + 1, $catalog, $xref);

        return $pdf;
    }

    /**
     * UTF-8 naar Windows-1252, de codering van de standaardletters. Een teken
     * dat er niet in zit wordt eerst zonder accent geprobeerd (ł wordt l),
     * en anders een vraagteken.
     */
    public static function latin(string $text): string
    {
        $out = '';

        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $converted = mb_convert_encoding($char, 'Windows-1252', 'UTF-8');

            if ('?' !== $converted || '?' === $char) {
                $out .= $converted;
                continue;
            }

            $plain = function_exists('remove_accents') ? remove_accents($char) : $char;
            $out .= 1 === preg_match('/^[\x20-\x7E]+$/', $plain) ? $plain : '?';
        }

        return $out;
    }

    /** Breedte in punten van al gecodeerde tekst. */
    public static function width(string $encoded, float $size, string $font = 'regular'): float
    {
        if ('mono' === $font) {
            return strlen($encoded) * 600 * $size / 1000;
        }

        $table = 'bold' === $font ? self::BOLD : self::REGULAR;
        $total = 0;

        foreach (str_split($encoded) as $byte) {
            $code = ord($byte);

            if ($code >= 32 && $code <= 126) {
                $total += $table[$code - 32];
            } else {
                // Letters met een accent zijn even breed als zonder; voor
                // het centreren van een regel is dat ruim nauwkeurig genoeg.
                $base = self::latin1Base($code);
                $total += null !== $base ? $table[ord($base) - 32] : 556;
            }
        }

        return $total * $size / 1000;
    }

    private static function latin1Base(int $code): ?string
    {
        $map = [
            'A' => [192, 197], 'C' => [199, 199], 'E' => [200, 203], 'I' => [204, 207], 'N' => [209, 209],
            'O' => [210, 214], 'U' => [217, 220], 'Y' => [221, 221], 'a' => [224, 229], 'c' => [231, 231],
            'e' => [232, 235], 'i' => [236, 239], 'n' => [241, 241], 'o' => [242, 246], 'u' => [249, 252],
            'y' => [253, 255], 's' => [154, 154], 'S' => [138, 138], 'z' => [158, 158], 'Z' => [142, 142],
        ];

        foreach ($map as $base => [$from, $to]) {
            if ($code >= $from && $code <= $to) {
                return $base;
            }
        }

        return null;
    }

    private static function fontKey(string $font): string
    {
        return ['regular' => 'F1', 'bold' => 'F2', 'mono' => 'F3'][$font] ?? 'F1';
    }

    private static function escape(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }

    /** @param array{0:float,1:float,2:float} $rgb */
    private static function rgb(array $rgb): string
    {
        return sprintf('%s %s %s', self::num($rgb[0]), self::num($rgb[1]), self::num($rgb[2]));
    }

    private static function num(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.3F', $value), '0'), '.');

        return '-0' === $text || '' === $text ? '0' : $text;
    }

    /** Helvetica, tekens 32 tot en met 126, in duizendsten van de lettergrootte. */
    private const REGULAR = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    /** Helvetica-Bold, tekens 32 tot en met 126. */
    private const BOLD = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
    ];
}
