<?php

namespace App\Services;

use App\Models\Report;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IncidentPhotoService
{
    public const DISK = 'report_photos';

    public const MAX_SIZE_BYTES = 5242880; // 5 MB

    public const MAX_DIMENSION = 4096;

    public const MAX_PIXELS = 12500000; // ~12.5 MP ceiling (~50 MB RGBA bitmap max)

    public const MIN_DIMENSION = 40;

    public const THUMB_MAX_BOX = 320;

    public const FULL_MAX_BOX = 1920;

    protected const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private AiTaskService $ai;

    public function __construct(private GeminiService $gemini, ?AiTaskService $ai = null)
    {
        $this->ai = $ai ?? new AiTaskService($gemini);
    }

    /**
     * Validate the uploaded file strictly by inspecting actual binary content,
     * dimensions, and magic bytes. Do NOT rely on client headers alone.
     *
     * @throws ValidationException
     */
    public function validateFile(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'photos' => [__('The uploaded file was corrupted or incomplete.')],
            ]);
        }

        if ($file->getSize() > self::MAX_SIZE_BYTES) {
            throw ValidationException::withMessages([
                'photos' => [__('Each photo must be under 5 MB.')],
            ]);
        }

        $realPath = $file->getRealPath();
        if (! $realPath || ! file_exists($realPath)) {
            throw ValidationException::withMessages([
                'photos' => [__('Could not read uploaded photo.')],
            ]);
        }

        // Deep MIME type inspection via fileinfo
        $detectedMime = self::detectMime($file);

        if (! $detectedMime || ! isset(self::ALLOWED_MIMES[$detectedMime])) {
            throw ValidationException::withMessages([
                'photos' => [__('Unsupported image format. Only JPEG, PNG, and WebP are accepted.')],
            ]);
        }

        // Validate image dimensions and header structure
        $imageInfo = @getimagesize($realPath);
        if ($imageInfo === false) {
            throw ValidationException::withMessages([
                'photos' => [__('The file is not a valid image or is corrupted.')],
            ]);
        }

        [$width, $height, $imageType] = $imageInfo;

        if ($width < self::MIN_DIMENSION || $height < self::MIN_DIMENSION) {
            throw ValidationException::withMessages([
                'photos' => [__('Image dimensions are too small (minimum 40x40 pixels).')],
            ]);
        }

        if ($width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw ValidationException::withMessages([
                'photos' => [__('Image dimensions exceed the maximum allowed limit of 4096x4096 pixels.')],
            ]);
        }

        if (($width * $height) > self::MAX_PIXELS) {
            throw ValidationException::withMessages([
                'photos' => [__('Image resolution exceeds the maximum allowed pixel budget (12.5 megapixels).')],
            ]);
        }

        // Guard against GD decompression memory exhaustion
        if (extension_loaded('gd')) {
            $estimatedRgbaBytes = (int) ($width * $height * 4 * 2.2);
            $limitBytes = self::memoryLimitBytes();
            if ($limitBytes > 0 && (memory_get_usage(true) + $estimatedRgbaBytes) > $limitBytes) {
                throw ValidationException::withMessages([
                    'photos' => [__('Image requires too much memory to decode safely. Please upload a smaller image.')],
                ]);
            }
        }

        // Check aspect ratio to prevent elongated image exploits
        $ratio = $width / max(1, $height);
        if ($ratio < 0.15 || $ratio > 6.67) {
            throw ValidationException::withMessages([
                'photos' => [__('Extreme image aspect ratios are not permitted.')],
            ]);
        }

        return [
            'mime' => $detectedMime,
            'extension' => self::ALLOWED_MIMES[$detectedMime],
            'width' => $width,
            'height' => $height,
        ];
    }

    public function advisoryCheck(UploadedFile $file): array
    {
        $sanitized = $this->prepareSanitizedImages($file, self::FULL_MAX_BOX, false);

        return $this->advisoryCheckBytes($sanitized['full'], $sanitized['mime']);
    }

    public function advisoryCheckBytes(string $cleanImageBytes, string $mime): array
    {
        if (! $this->gemini->enabled()) {
            return ['relevance' => 'unknown', 'faces_blur_suggested' => false, 'explicit_flagged' => false, 'advice' => 'AI photo check unavailable; manual moderation required.'];
        }

        $base64 = base64_encode($cleanImageBytes);
        $prompt = 'ROLE: incident photo moderator assistant. TASK: assess only whether the image appears relevant to a nighttime safety incident. CONSTRAINTS: never identify people or claim facts not visible. Return ONLY JSON: {"relevance":"relevant|irrelevant|uncertain","faces_blur_suggested":true|false,"explicit_flagged":true|false,"advice":"one moderator sentence"}';

        $result = $this->ai->visionJson('incident_photo_advisory', 'photo-v1', $prompt, $base64, $mime, 300);

        if (! is_array($result)) {
            return ['relevance' => 'unknown', 'faces_blur_suggested' => false, 'explicit_flagged' => false, 'advice' => 'AI photo check failed; manual moderation required.'];
        }

        return [
            'relevance' => in_array($result['relevance'] ?? null, ['relevant', 'irrelevant', 'uncertain'], true) ? $result['relevance'] : 'unknown',
            'faces_blur_suggested' => (bool) ($result['faces_blur_suggested'] ?? false),
            'explicit_flagged' => (bool) ($result['explicit_flagged'] ?? false),
            'advice' => mb_substr((string) ($result['advice'] ?? 'Manual moderation required.'), 0, 500),
        ];
    }

    /**
     * Validate, re-encode cleanly, and strip EXIF/XMP/comments for single public/evidence images.
     *
     * @return array{bytes: string, extension: string, mime: string}
     */
    public function sanitizeSingleImage(UploadedFile $file, int $maxBox = 1200): array
    {
        $sanitized = $this->prepareSanitizedImages($file, $maxBox, false);

        return [
            'bytes' => $sanitized['full'],
            'extension' => $sanitized['extension'],
            'mime' => $sanitized['mime'],
        ];
    }

    /**
     * Strip EXIF/metadata and optionally generate a sanitized thumbnail before AI inspection or storage.
     *
     * @return array{full: string, thumb: ?string, extension: string, mime: string}
     */
    protected function prepareSanitizedImages(UploadedFile $file, int $fullMaxBox = self::FULL_MAX_BOX, bool $withThumb = true): array
    {
        $meta = $this->validateFile($file);
        $realPath = $file->getRealPath();
        $ext = $meta['extension'];
        $rawBytes = file_get_contents($realPath);

        if ($rawBytes === false || $rawBytes === '') {
            throw ValidationException::withMessages([
                'photos' => [__('Could not read uploaded image bytes.')],
            ]);
        }

        if (extension_loaded('gd') && function_exists('imagecreatefromstring')) {
            $src = @imagecreatefromstring($rawBytes);

            if ($src === false) {
                throw ValidationException::withMessages([
                    'photos' => [__('The image file could not be decoded safely or appears corrupted.')],
                ]);
            }

            try {
                $origW = imagesx($src);
                $origH = imagesy($src);

                $actualExt = ($ext === 'webp' && ! function_exists('imagewebp')) ? 'jpg' : $ext;
                $actualMime = $actualExt === 'jpg' ? 'image/jpeg' : $meta['mime'];

                $fullImg = $this->resizeGd($src, $origW, $origH, $fullMaxBox);
                try {
                    $fullBytes = $this->encodeGd($fullImg, $actualExt);
                } finally {
                    imagedestroy($fullImg);
                }

                $thumbBytes = null;
                if ($withThumb) {
                    $thumbImg = $this->resizeGd($src, $origW, $origH, self::THUMB_MAX_BOX);
                    try {
                        $thumbBytes = $this->encodeGd($thumbImg, $actualExt);
                    } finally {
                        imagedestroy($thumbImg);
                    }
                }

                unset($rawBytes);

                return [
                    'full' => $fullBytes,
                    'thumb' => $thumbBytes,
                    'extension' => $actualExt,
                    'mime' => $actualMime,
                ];
            } finally {
                if (is_resource($src) || $src instanceof \GdImage) {
                    imagedestroy($src);
                }
            }
        }

        $cleanBytes = $this->stripBinaryMetadata($rawBytes, $meta['mime']);
        unset($rawBytes);

        return [
            'full' => $cleanBytes,
            'thumb' => $withThumb ? $cleanBytes : null,
            'extension' => $ext,
            'mime' => $meta['mime'],
        ];
    }

    public static function detectMime(UploadedFile $file): ?string
    {
        $realPath = $file->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            return null;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return null;
        }
        try {
            $mime = finfo_file($finfo, $realPath);

            return is_string($mime) ? $mime : null;
        } finally {
            finfo_close($finfo);
        }
    }

    /**
     * Process, strip EXIF metadata first (before AI or storage), generate a thumbnail,
     * and persist atomically to the private photo disk.
     *
     * @return array{path: string, thumbnail: string, size_bytes: int, ai_relevance: string, ai_faces_blur_suggested: bool, ai_explicit_flagged: bool, ai_advice: string}
     */
    public function processAndStore(UploadedFile $file, Report $report, bool $runAiAdvisory = true): array
    {
        $sanitized = $this->prepareSanitizedImages($file, self::FULL_MAX_BOX, true);
        $advice = $runAiAdvisory
            ? $this->advisoryCheckBytes($sanitized['full'], $sanitized['mime'])
            : [
                'relevance' => 'pending',
                'faces_blur_suggested' => false,
                'explicit_flagged' => false,
                'advice' => 'AI photo check queued for background analysis.',
            ];
        $ext = $sanitized['extension'];

        // Opaque non-guessable storage identifiers
        $hash = Str::random(40);
        $fullPath = "photos/{$hash}.{$ext}";
        $thumbPath = "thumbs/{$hash}_thumb.{$ext}";

        $disk = Storage::disk(self::DISK);

        $fullSaved = false;
        try {
            $fullSaved = (bool) $disk->put($fullPath, $sanitized['full'], 'private');
            if (! $fullSaved) {
                throw new \RuntimeException('Failed to store sanitized incident photo.');
            }

            $thumbSaved = (bool) $disk->put($thumbPath, (string) ($sanitized['thumb'] ?? $sanitized['full']), 'private');
            if (! $thumbSaved) {
                throw new \RuntimeException('Failed to store incident photo thumbnail.');
            }
        } catch (\Throwable $e) {
            if ($fullSaved && $disk->exists($fullPath)) {
                $disk->delete($fullPath);
            }
            if ($disk->exists($thumbPath)) {
                $disk->delete($thumbPath);
            }
            throw $e;
        }

        return [
            'path' => $fullPath,
            'thumbnail' => $thumbPath,
            'size_bytes' => strlen($sanitized['full']),
            'ai_relevance' => $advice['relevance'],
            'ai_faces_blur_suggested' => $advice['faces_blur_suggested'],
            'ai_explicit_flagged' => $advice['explicit_flagged'],
            'ai_advice' => $advice['advice'],
        ];
    }

    /**
     * Run AI safety advisory on an already-sanitized, already-persisted photo outside any DB transaction.
     */
    public function analyzeStoredPhotosForReport(Report $report): void
    {
        $photos = $report->photos()->where('ai_relevance', 'pending')->get();
        if ($photos->isEmpty()) {
            return;
        }

        $disk = Storage::disk(self::DISK);
        foreach ($photos as $photo) {
            if (! $disk->exists($photo->path)) {
                continue;
            }
            $bytes = $disk->get($photo->path);
            if (! is_string($bytes) || $bytes === '') {
                continue;
            }
            $ext = strtolower(pathinfo($photo->path, PATHINFO_EXTENSION));
            $mime = match ($ext) {
                'png' => 'image/png',
                'webp' => 'image/webp',
                default => 'image/jpeg',
            };
            $advice = $this->advisoryCheckBytes($bytes, $mime);
            $photo->update([
                'ai_relevance' => $advice['relevance'],
                'ai_faces_blur_suggested' => $advice['faces_blur_suggested'],
                'ai_explicit_flagged' => $advice['explicit_flagged'],
                'ai_advice' => $advice['advice'],
            ]);
        }
    }

    /**
     * Proportionally downscale an image to fit inside a max bounding box.
     *
     * @param  \GdImage|resource  $src
     * @return \GdImage|resource
     */
    protected function resizeGd($src, int $w, int $h, int $maxBox)
    {
        $scale = min($maxBox / max(1, $w), $maxBox / max(1, $h), 1.0);
        $newW = max(1, (int) round($w * $scale));
        $newH = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($newW, $newH);

        // Preserve alpha transparency for PNG and WebP
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $transparent);

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);

        return $dst;
    }

    /**
     * Encode GD image to clean binary bytes without EXIF metadata.
     *
     * @param  \GdImage|resource  $img
     */
    protected function encodeGd($img, string $ext): string
    {
        ob_start();
        match ($ext) {
            'png' => imagepng($img, null, 8),
            'webp' => function_exists('imagewebp') ? imagewebp($img, null, 85) : imagejpeg($img, null, 85),
            default => imagejpeg($img, null, 85),
        };

        return ob_get_clean();
    }

    /**
     * Pure-PHP binary metadata stripper for JPEG/PNG/WebP streams.
     * Removes JPEG APP1..APP15/COM and trailing post-EOI bytes, PNG metadata chunks,
     * and WebP EXIF/XMP/ICCP chunks. Rejects malformed or truncated streams.
     */
    public function stripBinaryMetadata(string $data, string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => $this->stripJpegExif($data),
            'image/png' => $this->stripPngMetadata($data),
            'image/webp' => $this->stripWebpMetadata($data),
            default => throw ValidationException::withMessages([
                'photos' => [__('Unsupported image format. Only JPEG, PNG, and WebP are accepted.')],
            ]),
        };
    }

    protected function stripPngMetadata(string $data): string
    {
        $sig = "\x89PNG\r\n\x1a\n";
        if (! str_starts_with($data, $sig)) {
            throw ValidationException::withMessages([
                'photos' => [__('Malformed or truncated PNG image stream.')],
            ]);
        }

        $len = strlen($data);
        $pos = 8;
        $out = $sig;
        $stripChunks = ['eXIf', 'tEXt', 'iTXt', 'zTXt', 'tIME', 'iCCP'];
        $seenIhdr = false;
        $seenIend = false;

        while (($pos + 12) <= $len) {
            $chunkLen = unpack('N', substr($data, $pos, 4))[1];
            $chunkType = substr($data, $pos + 4, 4);
            $totalChunkBytes = 12 + $chunkLen;
            if ($chunkLen < 0 || $chunkLen > 67108864 || ($pos + $totalChunkBytes) > $len) {
                throw ValidationException::withMessages([
                    'photos' => [__('Malformed or truncated PNG image stream.')],
                ]);
            }

            if ($chunkType === 'IHDR') {
                $seenIhdr = true;
            }

            if (! in_array($chunkType, $stripChunks, true)) {
                $out .= substr($data, $pos, $totalChunkBytes);
            }
            $pos += $totalChunkBytes;
            if ($chunkType === 'IEND') {
                $seenIend = true;
                break;
            }
        }

        if (! $seenIhdr || ! $seenIend) {
            throw ValidationException::withMessages([
                'photos' => [__('Malformed or truncated PNG image stream.')],
            ]);
        }

        return $out;
    }

    protected function stripWebpMetadata(string $data): string
    {
        if (strlen($data) < 12 || substr($data, 0, 4) !== 'RIFF' || substr($data, 8, 4) !== 'WEBP') {
            throw ValidationException::withMessages([
                'photos' => [__('Malformed or truncated WebP image stream.')],
            ]);
        }

        $len = strlen($data);
        $pos = 12;
        $chunks = '';
        $stripFourCc = ['EXIF', 'XMP ', 'ICCP'];
        $hasImageChunk = false;

        while (($pos + 8) <= $len) {
            $fourCc = substr($data, $pos, 4);
            $chunkSize = unpack('V', substr($data, $pos + 4, 4))[1];
            $paddedSize = $chunkSize + ($chunkSize % 2);
            $totalBytes = 8 + $paddedSize;
            if ($chunkSize < 0 || $chunkSize > 67108864 || ($pos + $totalBytes) > $len) {
                throw ValidationException::withMessages([
                    'photos' => [__('Malformed or truncated WebP image stream.')],
                ]);
            }

            if (in_array($fourCc, ['VP8 ', 'VP8L', 'VP8X'], true)) {
                $hasImageChunk = true;
            }

            if (! in_array($fourCc, $stripFourCc, true)) {
                $chunkBytes = substr($data, $pos, $totalBytes);
                if ($fourCc === 'VP8X' && $chunkSize >= 1) {
                    // Clear ICC (0x20), EXIF (0x08), XMP (0x04) feature flags since those chunks are stripped.
                    $flags = ord($chunkBytes[8]) & ~0x2C;
                    $chunkBytes[8] = chr($flags);
                }
                $chunks .= $chunkBytes;
            }
            $pos += $totalBytes;
        }

        if (! $hasImageChunk || $chunks === '') {
            throw ValidationException::withMessages([
                'photos' => [__('Malformed or truncated WebP image stream.')],
            ]);
        }

        return 'RIFF'.pack('V', 4 + strlen($chunks)).'WEBP'.$chunks;
    }

    protected static function memoryLimitBytes(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $val = (int) $raw;
        $unit = strtolower(substr($raw, -1));

        return match ($unit) {
            'g' => $val * 1024 * 1024 * 1024,
            'm' => $val * 1024 * 1024,
            'k' => $val * 1024,
            default => $val,
        };
    }

    /**
     * Strips JPEG APP1..APP15 (EXIF/GPS/XMP/ICC) and COM markers, plus any trailing bytes after EOI.
     */
    protected function stripJpegExif(string $data): string
    {
        if (strlen($data) < 4 || substr($data, 0, 2) !== "\xFF\xD8") {
            throw ValidationException::withMessages([
                'photos' => [__('Malformed or truncated JPEG image stream.')],
            ]);
        }

        $out = "\xFF\xD8";
        $len = strlen($data);
        $pos = 2;

        while ($pos < $len) {
            if ($data[$pos] !== "\xFF") {
                throw ValidationException::withMessages([
                    'photos' => [__('Malformed or truncated JPEG image stream.')],
                ]);
            }

            if ($pos + 1 >= $len) {
                throw ValidationException::withMessages([
                    'photos' => [__('Malformed or truncated JPEG image stream.')],
                ]);
            }

            $marker = ord($data[$pos + 1]);

            // Padding 0xFF bytes before marker
            if ($marker === 0xFF) {
                $pos++;

                continue;
            }

            // Explicit EOI marker: emit EOI only and drop all trailing post-EOI bytes.
            if ($marker === 0xD9) {
                $out .= "\xFF\xD9";
                break;
            }

            // SOS (Start of Scan): scan entropy stream cleanly until genuine EOI (FF D9), dropping post-EOI bytes.
            if ($marker === 0xDA) {
                if ($pos + 3 >= $len) {
                    throw ValidationException::withMessages([
                        'photos' => [__('Malformed or truncated JPEG image stream.')],
                    ]);
                }
                $sosLen = (ord($data[$pos + 2]) << 8) + ord($data[$pos + 3]);
                if ($sosLen < 2 || ($pos + 2 + $sosLen) > $len) {
                    throw ValidationException::withMessages([
                        'photos' => [__('Malformed or truncated JPEG image stream.')],
                    ]);
                }

                $scanPos = $pos + 2 + $sosLen;
                $eoiPos = null;
                while ($scanPos < $len - 1) {
                    if ($data[$scanPos] !== "\xFF") {
                        $scanPos++;

                        continue;
                    }
                    $next = ord($data[$scanPos + 1]);
                    if ($next === 0x00 || $next === 0xFF || ($next >= 0xD0 && $next <= 0xD7)) {
                        $scanPos += 2;

                        continue;
                    }
                    if ($next === 0xD9) {
                        $eoiPos = $scanPos + 2;
                        break;
                    }
                    $scanPos += 2;
                }

                if ($eoiPos === null) {
                    throw ValidationException::withMessages([
                        'photos' => [__('Malformed or truncated JPEG image stream.')],
                    ]);
                }

                $out .= substr($data, $pos, $eoiPos - $pos);
                break;
            }

            // Standalone markers without length
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $out .= substr($data, $pos, 2);
                $pos += 2;

                continue;
            }

            if ($pos + 3 >= $len) {
                break;
            }

            // Segment with length
            $segLen = (ord($data[$pos + 2]) << 8) + ord($data[$pos + 3]);
            if ($segLen < 2 || ($pos + 2 + $segLen) > $len) {
                break;
            }

            // Strip APP1..APP15 (EXIF/GPS/XMP/ICC/IPTC) and COM (0xFE) comments; keep APP0 (JFIF) and image frame markers
            if (($marker >= 0xE1 && $marker <= 0xEF) || $marker === 0xFE) {
                $pos += 2 + $segLen;
            } else {
                $out .= substr($data, $pos, 2 + $segLen);
                $pos += 2 + $segLen;
            }
        }

        return $out;
    }

    /**
     * Clean up files from storage disk safely.
     */
    public function deleteFile(?string $path): void
    {
        if (! $path) {
            return;
        }

        $disk = Storage::disk(self::DISK);
        if ($disk->exists($path)) {
            $disk->delete($path);
        }
    }
}
