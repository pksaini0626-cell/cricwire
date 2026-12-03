<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

class ImageOptimizeController extends Controller
{
    private const ALLOWED_HOSTS = [
        'cricketliveapi.com',
        'www.cricketliveapi.com',
        'cricwire.in',
        'www.cricwire.in',
    ];

    public function __invoke(Request $request): Response
    {
        $src = trim((string) $request->query('src', ''));
        $w = max(24, min(1200, (int) $request->query('w', 192)));
        $h = max(24, min(1200, (int) $request->query('h', 136)));
        $q = max(40, min(95, (int) $request->query('q', 78)));

        if ($src === '') {
            abort(404);
        }

        $cacheDir = storage_path('app/img-cache');
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }

        $cacheKey = sha1("{$src}|{$w}x{$h}|q{$q}") . '.webp';
        $cachePath = $cacheDir . DIRECTORY_SEPARATOR . $cacheKey;

        if (is_file($cachePath) && filesize($cachePath) > 0) {
            return response()->file($cachePath, [
                'Content-Type' => 'image/webp',
                'Cache-Control' => 'public, max-age=31536000, immutable',
            ]);
        }

        $rawBytes = $this->loadSourceBytes($src);
        if ($rawBytes === null || $rawBytes === '') {
            abort(404);
        }

        $gdImage = @imagecreatefromstring($rawBytes);
        if (!$gdImage) {
            abort(415);
        }

        $srcW = imagesx($gdImage);
        $srcH = imagesy($gdImage);
        if ($srcW <= 0 || $srcH <= 0) {
            imagedestroy($gdImage);
            abort(415);
        }

        // Cover-crop resize to exact target dimensions
        $scale = max($w / $srcW, $h / $srcH);
        $cropW = (int) round($w / $scale);
        $cropH = (int) round($h / $scale);
        $srcX = max(0, (int) floor(($srcW - $cropW) / 2));
        $srcY = max(0, (int) floor(($srcH - $cropH) / 2));

        $dst = imagecreatetruecolor($w, $h);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefill($dst, 0, 0, $transparent);

        imagecopyresampled($dst, $gdImage, 0, 0, $srcX, $srcY, $w, $h, $cropW, $cropH);
        imagedestroy($gdImage);

        ob_start();
        imagewebp($dst, null, $q);
        $webpBytes = ob_get_clean();
        imagedestroy($dst);

        if (!$webpBytes) {
            abort(500);
        }

        @file_put_contents($cachePath, $webpBytes, LOCK_EX);

        return response($webpBytes, 200, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    private function loadSourceBytes(string $src): ?string
    {
        // Local storage/ or public/ path
        if (str_starts_with($src, '/')) {
            $relative = ltrim($src, '/');
            if (str_contains($relative, '..')) {
                return null;
            }
            $publicPath = public_path($relative);
            if (is_file($publicPath)) {
                return @file_get_contents($publicPath) ?: null;
            }
            if (str_starts_with($relative, 'storage/')) {
                $storagePath = storage_path('app/public/' . substr($relative, 8));
                if (is_file($storagePath)) {
                    return @file_get_contents($storagePath) ?: null;
                }
            }
            return null;
        }

        // Remote URL (strictly whitelisted hosts)
        $parts = parse_url($src);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || !in_array($host, self::ALLOWED_HOSTS, true)) {
            return null;
        }

        // If it's our own domain pointing to /storage/..., read locally first
        if (in_array($host, ['cricwire.in', 'www.cricwire.in'], true) && isset($parts['path'])) {
            $local = $this->loadSourceBytes($parts['path']);
            if ($local !== null) {
                return $local;
            }
        }

        try {
            $res = Http::timeout(6)->withHeaders([
                'User-Agent' => 'CricwireImageOptimizer/1.0',
            ])->get($src);

            if ($res->successful()) {
                return $res->body();
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }
}
