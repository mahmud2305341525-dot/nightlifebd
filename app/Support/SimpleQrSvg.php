<?php

namespace App\Support;

/**
 * Self-contained pure-PHP ISO/IEC 18004 QR Code SVG generator (Byte mode, ECC-L, Versions 1-8).
 * Produces genuinely scannable vector SVGs with zero external network or library dependencies.
 */
class SimpleQrSvg
{
    /** @var array<int, array{size: int, total_data: int, blocks: list<array{data: int, ec: int}>, align: list<int>}> */
    private const VERSION_SPECS = [
        1 => ['size' => 21, 'total_data' => 19, 'blocks' => [['data' => 19, 'ec' => 7]], 'align' => []],
        2 => ['size' => 25, 'total_data' => 34, 'blocks' => [['data' => 34, 'ec' => 10]], 'align' => [6, 18]],
        3 => ['size' => 29, 'total_data' => 55, 'blocks' => [['data' => 55, 'ec' => 15]], 'align' => [6, 22]],
        4 => ['size' => 33, 'total_data' => 80, 'blocks' => [['data' => 80, 'ec' => 20]], 'align' => [6, 26]],
        5 => ['size' => 37, 'total_data' => 108, 'blocks' => [['data' => 108, 'ec' => 26]], 'align' => [6, 30]],
        6 => ['size' => 41, 'total_data' => 136, 'blocks' => [['data' => 68, 'ec' => 18], ['data' => 68, 'ec' => 18]], 'align' => [6, 34]],
        7 => ['size' => 45, 'total_data' => 156, 'blocks' => [['data' => 78, 'ec' => 20], ['data' => 78, 'ec' => 20]], 'align' => [6, 22, 38]],
        8 => ['size' => 49, 'total_data' => 194, 'blocks' => [['data' => 97, 'ec' => 24], ['data' => 97, 'ec' => 24]], 'align' => [6, 24, 42]],
    ];

    /**
     * Format strings for ECC Level L (01) with masks 0..7 after BCH(15,5) + XOR 0x5412.
     *
     * @var list<int>
     */
    private const FORMAT_L = [
        0x77C4, 0x72F3, 0x7DAA, 0x789D,
        0x662F, 0x6318, 0x6C41, 0x6976,
    ];

    /** @var list<int> */
    private const VERSION_INFO = [
        7 => 0x07C94,
        8 => 0x085BC,
    ];

    public static function render(string $payload, int $sizePx = 220): string
    {
        $bytes = array_values(unpack('C*', $payload) ?: []);
        $byteLen = count($bytes);

        $version = 1;
        foreach (self::VERSION_SPECS as $ver => $spec) {
            if ($byteLen + 2 <= $spec['total_data']) {
                $version = $ver;
                break;
            }
            $version = $ver;
        }

        $spec = self::VERSION_SPECS[$version];
        $n = $spec['size'];

        $dataCodewords = self::encodeByteData($bytes, $spec['total_data']);
        $codewords = self::interleaveWithEcc($dataCodewords, $spec['blocks']);

        $modules = array_fill(0, $n, array_fill(0, $n, false));
        $isFunction = array_fill(0, $n, array_fill(0, $n, false));

        self::drawFunctionPatterns($modules, $isFunction, $n, $spec['align'], $version);
        self::drawCodewords($modules, $isFunction, $n, $codewords);

        $bestMask = 0;
        $bestPenalty = PHP_INT_MAX;
        $bestGrid = $modules;

        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = self::applyMask($modules, $isFunction, $n, $mask);
            self::drawFormatBits($candidate, $n, $mask);
            $penalty = self::penaltyScore($candidate, $n);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $bestMask = $mask;
                $bestGrid = $candidate;
            }
        }

        $quiet = 3;
        $vb = $n + ($quiet * 2);
        $paths = [];
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($bestGrid[$y][$x]) {
                    $mx = $x + $quiet;
                    $my = $y + $quiet;
                    $paths[] = "M{$mx},{$my}h1v1h-1z";
                }
            }
        }

        $d = implode('', $paths);

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$vb.' '.$vb.'" width="'.$sizePx.'" height="'.$sizePx.'" shape-rendering="crispEdges" role="img" aria-label="QR Code">'
            .'<rect width="'.$vb.'" height="'.$vb.'" fill="#ffffff"/>'
            .'<path d="'.$d.'" fill="#0f172a"/>'
            .'</svg>';
    }

    /**
     * @param  list<int>  $bytes
     * @return list<int>
     */
    private static function encodeByteData(array $bytes, int $capacityBytes): array
    {
        $maxPayload = max(0, $capacityBytes - 2);
        if (count($bytes) > $maxPayload) {
            $bytes = array_slice($bytes, 0, $maxPayload);
        }

        $bits = '';
        // Mode indicator: Byte (0100)
        $bits .= '0100';
        // Character count (8 bits for versions 1-9)
        $bits .= str_pad(decbin(count($bytes)), 8, '0', STR_PAD_LEFT);
        foreach ($bytes as $b) {
            $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
        }

        $capBits = $capacityBytes * 8;
        $terminator = min(4, $capBits - strlen($bits));
        if ($terminator > 0) {
            $bits .= str_repeat('0', $terminator);
        }
        if ((strlen($bits) % 8) !== 0) {
            $bits .= str_repeat('0', 8 - (strlen($bits) % 8));
        }

        $codewords = [];
        for ($i = 0; $i < strlen($bits); $i += 8) {
            $codewords[] = bindec(substr($bits, $i, 8));
        }

        $pads = [0xEC, 0x11];
        $padIdx = 0;
        while (count($codewords) < $capacityBytes) {
            $codewords[] = $pads[$padIdx % 2];
            $padIdx++;
        }

        return $codewords;
    }

    /**
     * @param  list<int>  $data
     * @param  list<array{data: int, ec: int}>  $blocksSpec
     * @return list<int>
     */
    private static function interleaveWithEcc(array $data, array $blocksSpec): array
    {
        $offset = 0;
        $dataBlocks = [];
        $ecBlocks = [];

        foreach ($blocksSpec as $b) {
            $chunk = array_slice($data, $offset, $b['data']);
            $offset += $b['data'];
            $dataBlocks[] = $chunk;
            $ecBlocks[] = self::reedSolomonCompute($chunk, $b['ec']);
        }

        $result = [];
        $maxDataLen = max(array_map('count', $dataBlocks));
        for ($i = 0; $i < $maxDataLen; $i++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$i])) {
                    $result[] = $block[$i];
                }
            }
        }

        $maxEcLen = max(array_map('count', $ecBlocks));
        for ($i = 0; $i < $maxEcLen; $i++) {
            foreach ($ecBlocks as $ec) {
                if (isset($ec[$i])) {
                    $result[] = $ec[$i];
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<int>  $data
     * @return list<int>
     */
    private static function reedSolomonCompute(array $data, int $degree): array
    {
        $gen = [1];
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            for ($j = 0; $j < count($gen); $j++) {
                $next[$j] ^= $gen[$j];
                $next[$j + 1] ^= self::gfMultiply($gen[$j], $root);
            }
            $gen = $next;
            $root = self::gfMultiply($root, 2);
        }

        $rem = array_fill(0, $degree, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ $rem[0];
            array_shift($rem);
            $rem[] = 0;
            for ($j = 0; $j < $degree; $j++) {
                $rem[$j] ^= self::gfMultiply($gen[$j + 1], $factor);
            }
        }

        return $rem;
    }

    private static function gfMultiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z & 0xFF;
    }

    /**
     * @param  list<list<bool>>  $modules
     * @param  list<list<bool>>  $isFunction
     * @param  list<int>  $align
     */
    private static function drawFunctionPatterns(array &$modules, array &$isFunction, int $n, array $align, int $version): void
    {
        // Timing patterns
        for ($i = 0; $i < $n; $i++) {
            self::setFunctionModule($modules, $isFunction, 6, $i, ($i % 2) === 0);
            self::setFunctionModule($modules, $isFunction, $i, 6, ($i % 2) === 0);
        }

        // Finder patterns + separators
        self::drawFinder($modules, $isFunction, $n, 3, 3);
        self::drawFinder($modules, $isFunction, $n, $n - 4, 3);
        self::drawFinder($modules, $isFunction, $n, 3, $n - 4);

        // Alignment patterns
        $numAlign = count($align);
        for ($i = 0; $i < $numAlign; $i++) {
            for ($j = 0; $j < $numAlign; $j++) {
                if (! (($i === 0 && $j === 0) || ($i === 0 && $j === $numAlign - 1) || ($i === $numAlign - 1 && $j === 0))) {
                    self::drawAlignment($modules, $isFunction, $align[$i], $align[$j]);
                }
            }
        }

        // Reserve format areas
        for ($i = 0; $i <= 8; $i++) {
            if ($i !== 6) {
                self::setFunctionModule($modules, $isFunction, 8, $i, false);
                self::setFunctionModule($modules, $isFunction, $i, 8, false);
            }
        }
        for ($i = 0; $i < 8; $i++) {
            self::setFunctionModule($modules, $isFunction, $n - 1 - $i, 8, false);
            self::setFunctionModule($modules, $isFunction, 8, $n - 1 - $i, false);
        }
        // Dark module
        self::setFunctionModule($modules, $isFunction, 8, $n - 8, true);

        // Version info (v7+)
        if ($version >= 7 && isset(self::VERSION_INFO[$version])) {
            $bits = self::VERSION_INFO[$version];
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a = intdiv($i, 3);
                $b = ($i % 3) + $n - 11;
                self::setFunctionModule($modules, $isFunction, $a, $b, $bit);
                self::setFunctionModule($modules, $isFunction, $b, $a, $bit);
            }
        }
    }

    /**
     * @param  list<list<bool>>  $modules
     * @param  list<list<bool>>  $isFunction
     */
    private static function setFunctionModule(array &$modules, array &$isFunction, int $x, int $y, bool $isDark): void
    {
        $modules[$y][$x] = $isDark;
        $isFunction[$y][$x] = true;
    }

    /**
     * @param  list<list<bool>>  $modules
     * @param  list<list<bool>>  $isFunction
     */
    private static function drawFinder(array &$modules, array &$isFunction, int $n, int $cx, int $cy): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $xx = $cx + $dx;
                $yy = $cy + $dy;
                if ($xx < 0 || $xx >= $n || $yy < 0 || $yy >= $n) {
                    continue;
                }
                $dist = max(abs($dx), abs($dy));
                self::setFunctionModule($modules, $isFunction, $xx, $yy, $dist !== 2 && $dist !== 4);
            }
        }
    }

    /**
     * @param  list<list<bool>>  $modules
     * @param  list<list<bool>>  $isFunction
     */
    private static function drawAlignment(array &$modules, array &$isFunction, int $cx, int $cy): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $dist = max(abs($dx), abs($dy));
                self::setFunctionModule($modules, $isFunction, $cx + $dx, $cy + $dy, $dist !== 1);
            }
        }
    }

    /**
     * @param  list<list<bool>>  $modules
     * @param  list<list<bool>>  $isFunction
     * @param  list<int>  $codewords
     */
    private static function drawCodewords(array &$modules, array $isFunction, int $n, array $codewords): void
    {
        $bitIdx = 0;
        $totalBits = count($codewords) * 8;
        $upward = true;

        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $n; $vert++) {
                $y = $upward ? ($n - 1 - $vert) : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if (! $isFunction[$y][$x] && $bitIdx < $totalBits) {
                        $byte = $codewords[intdiv($bitIdx, 8)];
                        $modules[$y][$x] = (($byte >> (7 - ($bitIdx % 8))) & 1) === 1;
                        $bitIdx++;
                    }
                }
            }
            $upward = ! $upward;
        }
    }

    /**
     * @param  list<list<bool>>  $modules
     * @param  list<list<bool>>  $isFunction
     * @return list<list<bool>>
     */
    private static function applyMask(array $modules, array $isFunction, int $n, int $mask): array
    {
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($isFunction[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => (($x + $y) % 2) === 0,
                    1 => ($y % 2) === 0,
                    2 => ($x % 3) === 0,
                    3 => (($x + $y) % 3) === 0,
                    4 => ((intdiv($y, 2) + intdiv($x, 3)) % 2) === 0,
                    5 => (($x * $y) % 2) + (($x * $y) % 3) === 0,
                    6 => (((($x * $y) % 2) + (($x * $y) % 3)) % 2) === 0,
                    default => (((($x + $y) % 2) + (($x * $y) % 3)) % 2) === 0,
                };
                if ($invert) {
                    $modules[$y][$x] = ! $modules[$y][$x];
                }
            }
        }

        return $modules;
    }

    /**
     * @param  list<list<bool>>  $modules
     */
    private static function drawFormatBits(array &$modules, int $n, int $mask): void
    {
        $bits = self::FORMAT_L[$mask];
        for ($i = 0; $i <= 5; $i++) {
            $modules[$i][8] = (($bits >> $i) & 1) === 1;
        }
        $modules[7][8] = (($bits >> 6) & 1) === 1;
        $modules[8][8] = (($bits >> 7) & 1) === 1;
        $modules[8][7] = (($bits >> 8) & 1) === 1;
        for ($i = 9; $i < 15; $i++) {
            $modules[8][14 - $i] = (($bits >> $i) & 1) === 1;
        }

        for ($i = 0; $i < 8; $i++) {
            $modules[8][$n - 1 - $i] = (($bits >> $i) & 1) === 1;
        }
        for ($i = 8; $i < 15; $i++) {
            $modules[$n - 15 + $i][8] = (($bits >> $i) & 1) === 1;
        }
        $modules[$n - 8][8] = true;
    }

    /**
     * @param  list<list<bool>>  $m
     */
    private static function penaltyScore(array $m, int $n): int
    {
        $score = 0;
        for ($y = 0; $y < $n; $y++) {
            $runColor = false;
            $runLen = 0;
            for ($x = 0; $x < $n; $x++) {
                if ($m[$y][$x] === $runColor) {
                    $runLen++;
                    if ($runLen === 5) {
                        $score += 3;
                    } elseif ($runLen > 5) {
                        $score++;
                    }
                } else {
                    $runColor = $m[$y][$x];
                    $runLen = 1;
                }
            }
        }
        for ($x = 0; $x < $n; $x++) {
            $runColor = false;
            $runLen = 0;
            for ($y = 0; $y < $n; $y++) {
                if ($m[$y][$x] === $runColor) {
                    $runLen++;
                    if ($runLen === 5) {
                        $score += 3;
                    } elseif ($runLen > 5) {
                        $score++;
                    }
                } else {
                    $runColor = $m[$y][$x];
                    $runLen = 1;
                }
            }
        }

        return $score;
    }
}
