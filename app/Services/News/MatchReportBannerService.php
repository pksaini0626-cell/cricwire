<?php

namespace App\Services\News;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MatchReportBannerService
{
    private const WIDTH = 1200;
    private const HEIGHT = 630;

    /**
     * Generate a 1200x630 dark-gaming match result banner PNG and store it on the public disk.
     *
     * @param  array{
     *     match_id: string|int,
     *     series_name?: ?string,
     *     match_number?: ?string,
     *     team_a_name: string,
     *     team_a_short?: ?string,
     *     team_a_score?: ?string,
     *     team_b_name: string,
     *     team_b_short?: ?string,
     *     team_b_score?: ?string,
     *     result_text: string,
     *     potm?: ?string,
     * }  $data
     * @return string Relative path on public disk (e.g. "news/banners/ind-vs-aus-12345.png")
     */
    public function generate(array $data): string
    {
        $img = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagealphablending($img, true);
        imagesavealpha($img, true);

        // Colors
        $bgTop = [11, 15, 25];       // #0b0f19
        $bgBottom = [17, 24, 39];    // #111827
        $this->drawVerticalGradient($img, $bgTop, $bgBottom);

        // Subtle stadium grid lines
        $gridColor = imagecolorallocatealpha($img, 255, 255, 255, 120);
        for ($x = 0; $x < self::WIDTH; $x += 60) {
            imageline($img, $x, 0, $x, self::HEIGHT, $gridColor);
        }
        for ($y = 0; $y < self::HEIGHT; $y += 60) {
            imageline($img, 0, $y, self::WIDTH, $y, $gridColor);
        }

        // Subtle corner glow accents (emerald top-left, amber bottom-right)
        $emeraldGlow = imagecolorallocatealpha($img, 16, 185, 129, 114);
        $amberGlow = imagecolorallocatealpha($img, 245, 158, 11, 115);
        imagefilledellipse($img, 120, 80, 460, 320, $emeraldGlow);
        imagefilledellipse($img, 1080, 560, 520, 340, $amberGlow);

        // Outer border frame
        $borderColor = imagecolorallocatealpha($img, 255, 255, 255, 105);
        imagerectangle($img, 24, 24, self::WIDTH - 25, self::HEIGHT - 25, $borderColor);

        $fontRegular = $this->resolveFont(false);
        $fontBold = $this->resolveFont(true);

        $white = imagecolorallocate($img, 248, 250, 252);
        $muted = imagecolorallocate($img, 148, 163, 184);
        $amber = imagecolorallocate($img, 251, 191, 36);
        $emerald = imagecolorallocate($img, 52, 211, 153);
        $darkCard = imagecolorallocatealpha($img, 15, 23, 42, 25);
        $cardBorder = imagecolorallocatealpha($img, 51, 65, 85, 40);

        // 1. Top-left: Cricwire Logo
        $this->drawLogo($img, 52, 48, 44);

        // Top-left badge: MATCH REPORT
        $badgeBg = imagecolorallocatealpha($img, 245, 158, 11, 95);
        $this->drawRoundedRect($img, 52, 108, 210, 140, 6, $badgeBg);
        $this->drawText($img, 'MATCH REPORT', 66, 130, 12, $fontBold, $amber);

        // 2. Top-right: Series Name & Match Number
        $seriesLabel = trim((string) ($data['series_name'] ?? 'Cricket Match'));
        $matchNum = trim((string) ($data['match_number'] ?? ''));
        $headerMeta = $matchNum !== '' ? "{$matchNum}  •  {$seriesLabel}" : $seriesLabel;
        $headerMeta = Str::limit(mb_strtoupper($headerMeta), 56);
        $this->drawTextRight($img, $headerMeta, self::WIDTH - 54, 78, 14, $fontBold, $muted);

        // 3. Center Scoreboard Cards (Team A vs Team B)
        $cardY = 175;
        $cardH = 200;
        $cardW = 490;

        // Team A Card
        $this->drawRoundedRect($img, 52, $cardY, 52 + $cardW, $cardY + $cardH, 14, $darkCard);
        $this->drawRoundedRectBorder($img, 52, $cardY, 52 + $cardW, $cardY + $cardH, 14, $cardBorder);

        $teamAName = Str::limit(mb_strtoupper((string) ($data['team_a_short'] ?: $data['team_a_name'])), 18);
        $teamAScore = trim((string) ($data['team_a_score'] ?? '')) ?: '—';
        $this->drawTextCentered($img, $teamAName, 52, 52 + $cardW, $cardY + 62, 24, $fontBold, $muted);
        $this->drawTextCentered($img, $teamAScore, 52, 52 + $cardW, $cardY + 135, 34, $fontBold, $white);

        // VS Pill in center
        $vsBg = imagecolorallocate($img, 30, 41, 59);
        imagefilledellipse($img, 600, $cardY + 100, 64, 64, $vsBg);
        $this->drawTextCentered($img, 'VS', 568, 632, $cardY + 109, 18, $fontBold, $amber);

        // Team B Card
        $teamBX = self::WIDTH - 52 - $cardW;
        $this->drawRoundedRect($img, $teamBX, $cardY, $teamBX + $cardW, $cardY + $cardH, 14, $darkCard);
        $this->drawRoundedRectBorder($img, $teamBX, $cardY, $teamBX + $cardW, $cardY + $cardH, 14, $cardBorder);

        $teamBName = Str::limit(mb_strtoupper((string) ($data['team_b_short'] ?: $data['team_b_name'])), 18);
        $teamBScore = trim((string) ($data['team_b_score'] ?? '')) ?: '—';
        $this->drawTextCentered($img, $teamBName, $teamBX, $teamBX + $cardW, $cardY + 62, 24, $fontBold, $muted);
        $this->drawTextCentered($img, $teamBScore, $teamBX, $teamBX + $cardW, $cardY + 135, 34, $fontBold, $white);

        // 4. Highlighted Winner Banner
        $resultText = Str::limit(mb_strtoupper(trim((string) ($data['result_text'] ?? 'MATCH COMPLETED'))), 64);
        $winnerBg = imagecolorallocatealpha($img, 16, 185, 129, 92);
        $winnerBorder = imagecolorallocate($img, 16, 185, 129);
        $this->drawRoundedRect($img, 120, 405, self::WIDTH - 120, 468, 12, $winnerBg);
        $this->drawRoundedRectBorder($img, 120, 405, self::WIDTH - 120, 468, 12, $winnerBorder);
        $this->drawTextCentered($img, $resultText, 120, self::WIDTH - 120, 446, 20, $fontBold, $emerald);

        // 5. Optional Player of the Match Badge
        $potm = trim((string) ($data['potm'] ?? ''));
        if ($potm !== '') {
            $potmText = 'PLAYER OF THE MATCH: ' . Str::limit(mb_strtoupper($potm), 36);
            $this->drawTextCentered($img, $potmText, 120, self::WIDTH - 120, 508, 14, $fontBold, $amber);
        }

        // 6. Bottom Footer Watermark
        imageline($img, 52, 548, self::WIDTH - 52, 548, $cardBorder);
        $this->drawText($img, 'cricwire.in', 52, 584, 16, $fontBold, $white);
        $this->drawTextRight($img, 'LIVE SCORES  •  MATCH REPORTS  •  SQUAD BATTLES', self::WIDTH - 52, 584, 12, $fontRegular, $muted);

        // Save to public storage
        $slug = Str::slug(($data['team_a_short'] ?? $data['team_a_name']) . '-vs-' . ($data['team_b_short'] ?? $data['team_b_name']) . '-' . $data['match_id']);
        $relativePath = 'news/banners/' . $slug . '-' . time() . '.png';

        ob_start();
        imagepng($img, null, 6);
        $pngBytes = ob_get_clean();
        imagedestroy($img);

        Storage::disk('public')->put($relativePath, $pngBytes);

        return $relativePath;
    }

    private function drawVerticalGradient($img, array $top, array $bottom): void
    {
        for ($y = 0; $y < self::HEIGHT; $y++) {
            $ratio = $y / self::HEIGHT;
            $r = (int) round($top[0] + ($bottom[0] - $top[0]) * $ratio);
            $g = (int) round($top[1] + ($bottom[1] - $top[1]) * $ratio);
            $b = (int) round($top[2] + ($bottom[2] - $top[2]) * $ratio);
            $color = imagecolorallocate($img, $r, $g, $b);
            imageline($img, 0, $y, self::WIDTH, $y, $color);
        }
    }

    private function drawLogo($img, int $x, int $y, int $targetHeight): void
    {
        $logoPath = public_path('images/cricwire-logo.png');
        if (!is_file($logoPath)) {
            $this->drawText($img, 'CRICWIRE', $x, $y + 30, 24, $this->resolveFont(true), imagecolorallocate($img, 248, 250, 252));
            return;
        }

        $logo = @imagecreatefrompng($logoPath);
        if (!$logo) {
            return;
        }

        $origW = imagesx($logo);
        $origH = imagesy($logo);
        if ($origW > 0 && $origH > 0) {
            $targetWidth = (int) round($origW * ($targetHeight / $origH));
            imagecopyresampled($img, $logo, $x, $y, 0, 0, $targetWidth, $targetHeight, $origW, $origH);
        }
        imagedestroy($logo);
    }

    private function resolveFont(bool $bold): ?string
    {
        $candidates = $bold
            ? [
                public_path('fonts/Inter-Bold.ttf'),
                'C:\\Windows\\Fonts\\segoeuib.ttf',
                'C:\\Windows\\Fonts\\arialbd.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
            ]
            : [
                public_path('fonts/Inter-Regular.ttf'),
                'C:\\Windows\\Fonts\\segoeui.ttf',
                'C:\\Windows\\Fonts\\arial.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
            ];

        foreach ($candidates as $path) {
            if ($path && is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private function drawText($img, string $text, int $x, int $y, int $size, ?string $font, int $color): void
    {
        if ($font && function_exists('imagettftext')) {
            imagettftext($img, $size, 0, $x, $y, $color, $font, $text);
        } else {
            imagestring($img, 5, $x, $y - 14, $text, $color);
        }
    }

    private function drawTextRight($img, string $text, int $rightX, int $y, int $size, ?string $font, int $color): void
    {
        if ($font && function_exists('imagettfbbox')) {
            $box = imagettfbbox($size, 0, $font, $text);
            $textW = abs($box[2] - $box[0]);
            imagettftext($img, $size, 0, $rightX - $textW, $y, $color, $font, $text);
        } else {
            $textW = strlen($text) * 9;
            imagestring($img, 5, $rightX - $textW, $y - 14, $text, $color);
        }
    }

    private function drawTextCentered($img, string $text, int $leftX, int $rightX, int $y, int $size, ?string $font, int $color): void
    {
        $areaW = $rightX - $leftX;
        if ($font && function_exists('imagettfbbox')) {
            $box = imagettfbbox($size, 0, $font, $text);
            $textW = abs($box[2] - $box[0]);
            $x = $leftX + (int) round(($areaW - $textW) / 2);
            imagettftext($img, $size, 0, $x, $y, $color, $font, $text);
        } else {
            $textW = strlen($text) * 9;
            $x = $leftX + (int) round(($areaW - $textW) / 2);
            imagestring($img, 5, $x, $y - 14, $text, $color);
        }
    }

    private function drawRoundedRect($img, int $x1, int $y1, int $x2, int $y2, int $r, int $color): void
    {
        imagefilledrectangle($img, $x1 + $r, $y1, $x2 - $r, $y2, $color);
        imagefilledrectangle($img, $x1, $y1 + $r, $x2, $y2 - $r, $color);
        imagefilledellipse($img, $x1 + $r, $y1 + $r, $r * 2, $r * 2, $color);
        imagefilledellipse($img, $x2 - $r, $y1 + $r, $r * 2, $r * 2, $color);
        imagefilledellipse($img, $x1 + $r, $y2 - $r, $r * 2, $r * 2, $color);
        imagefilledellipse($img, $x2 - $r, $y2 - $r, $r * 2, $r * 2, $color);
    }

    private function drawRoundedRectBorder($img, int $x1, int $y1, int $x2, int $y2, int $r, int $color): void
    {
        imageline($img, $x1 + $r, $y1, $x2 - $r, $y1, $color);
        imageline($img, $x1 + $r, $y2, $x2 - $r, $y2, $color);
        imageline($img, $x1, $y1 + $r, $x1, $y2 - $r, $color);
        imageline($img, $x2, $y1 + $r, $x2, $y2 - $r, $color);
    }
}
