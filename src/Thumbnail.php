<?php

declare(strict_types=1);

/**
 * EvdirThumbnail — the hardened image-preview streamer.
 *
 * Replaces the legacy `__generatePreview` (index.php 910-958) and closes two
 * defects (docs/plans/02-security.md §3.9):
 *
 *  - V5 (arbitrary file read via `?preview=`): stream() assumes the caller —
 *    the dispatcher — has ALREADY resolved the path through EvdirPath and
 *    proven it is a real, in-jail file. This class does no path building; it
 *    only decodes a trusted absolute path. The old raw-`$_GET['preview']` sink
 *    is gone.
 *  - V12 (GD decompression bomb): withinPixelBudget() rejects any image whose
 *    pixel count exceeds MAX_PIXELS (e.g. a 64000×64000 "bomb" PNG that is a
 *    few KB on disk but ~12 GB decoded) BEFORE any imagecreatefrom* decode.
 *
 * Output discipline: the emitted Content-Type is FIXED to our re-encoder's
 * format (PNG), never the sniffed input mime (which is attacker-influenced —
 * the old line 943 bug), and `X-Content-Type-Options: nosniff` is sent.
 *
 * The pure predicates (isPreviewableType / withinPixelBudget / targetDimensions)
 * carry no side effects so they are unit-testable without headers or GD output;
 * only stream() touches the wire, and it always exits (`never`).
 */
final class EvdirThumbnail
{
    /**
     * Hard cap on total decoded pixels (width × height). 40 megapixels is well
     * above any legitimate thumbnail source yet rejects decompression bombs
     * long before GD tries to allocate ~4 bytes/pixel. (V12.)
     */
    public const int MAX_PIXELS = 40_000_000;

    /** The longest edge, in pixels, of a generated thumbnail. */
    public const int DEFAULT_MAX_EDGE = 250;

    public function __construct(
        private readonly EvdirConfig $config,
    ) {
    }

    /**
     * Whether an `IMAGETYPE_*` constant is one we are willing to decode and
     * re-encode. Restricted to the four broadly-supported raster formats.
     */
    public function isPreviewableType(int $imagetype): bool
    {
        return in_array(
            $imagetype,
            [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP],
            true,
        );
    }

    /**
     * Whether an image of the given dimensions is safe to decode — i.e. its
     * pixel count is within MAX_PIXELS and both dimensions are positive.
     * (V12 decompression-bomb guard.)
     */
    public function withinPixelBudget(int $width, int $height): bool
    {
        if ($width <= 0 || $height <= 0) {
            return false;
        }

        // Both dimensions are bounded by real image headers; on 64-bit PHP this
        // product cannot overflow before it is compared against MAX_PIXELS.
        return $width * $height <= self::MAX_PIXELS;
    }

    /**
     * Aspect-preserving thumbnail dimensions. Never upscales: an image already
     * within `$max` on both edges is returned unchanged. The result is clamped
     * so neither edge is below 1px.
     *
     * @return array{0:int, 1:int} [width, height]
     */
    public function targetDimensions(int $width, int $height, int $max = self::DEFAULT_MAX_EDGE): array
    {
        if ($width <= 0 || $height <= 0) {
            return [1, 1];
        }

        $longest = max($width, $height);
        // min(1.0, …) guarantees we only ever shrink, never enlarge.
        $scale = min(1.0, $max / $longest);

        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        return [$w, $h];
    }

    /**
     * Stream a resized PNG thumbnail of a trusted, in-jail image file, then
     * exit. The path is assumed to have been resolved and jailed by the
     * dispatcher (this class never touches user input). Always exits.
     *
     * Failure modes emit a bare status code + generic body and exit:
     *   404 — not an image getimagesize() can read a header for
     *   415 — a real image but not a previewable type
     *   403 — exceeds the pixel budget (bomb guard, V12)
     *   500 — GD decode failed unexpectedly
     */
    public function stream(string $absPath): never
    {
        // Header-only probe: cheap, and false for anything GD can't read.
        $info = @getimagesize($absPath);
        if ($info === false) {
            $this->fail(404, 'Not found');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        $type = (int) $info[2];

        if (!$this->isPreviewableType($type)) {
            $this->fail(415, 'Unsupported media type');
        }

        if (!$this->withinPixelBudget($width, $height)) {
            // Reject the bomb before any decode allocation. (V12.)
            $this->fail(403, 'Image too large');
        }

        $source = $this->createFrom($absPath, $type);
        if ($source === false) {
            $this->fail(500, 'Could not read image');
        }

        // Derive source dimensions from the decoded resource (normalised GD
        // casing) rather than trusting the header a second time.
        $srcW = imagesx($source);
        $srcH = imagesy($source);
        [$dstW, $dstH] = $this->targetDimensions($srcW, $srcH);

        $dest = imagecreatetruecolor($dstW, $dstH);
        if ($dest === false) {
            imagedestroy($source);
            $this->fail(500, 'Could not allocate image');
        }

        // Preserve transparency for formats that carry an alpha channel.
        imagealphablending($dest, false);
        imagesavealpha($dest, true);
        imagecopyresampled($dest, $source, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
        imagedestroy($source);

        // FIXED content type matching our OUTPUT encoder (PNG), NOT the sniffed
        // input mime (§3.9). nosniff stops content-type confusion downstream.
        header('Content-Type: image/png');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline');
        imagepng($dest);
        imagedestroy($dest);

        exit;
    }

    /**
     * Decode a source image with the GD function matching its detected type.
     * WebP support depends on the GD build; guarded so a missing function
     * degrades to a handled false rather than a fatal.
     *
     * @return \GdImage|false
     */
    private function createFrom(string $absPath, int $type): \GdImage|false
    {
        return match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($absPath),
            IMAGETYPE_PNG  => @imagecreatefrompng($absPath),
            IMAGETYPE_GIF  => @imagecreatefromgif($absPath),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp')
                ? @imagecreatefromwebp($absPath)
                : false,
            default => false,
        };
    }

    /**
     * Emit a bare status code + generic body, then exit. Generic on purpose so
     * a failure never becomes a path/type oracle (§3.10).
     */
    private function fail(int $status, string $message): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo $message;

        exit;
    }
}
