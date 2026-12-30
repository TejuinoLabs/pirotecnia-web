<?php

namespace App\Services\Website\Organizer;

use Illuminate\Validation\ValidationException;

final class VideoUrl
{
    public function normalize(?string $value): ?array
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        $url = parse_url($value);
        if (! $url || ($url['scheme'] ?? '') !== 'https' || isset($url['user'],$url['pass']) || isset($url['user']) || isset($url['port']) || preg_match('/[\x00-\x20<>"\']/', $value)) {
            $this->invalid();
        }
        $host = strtolower($url['host'] ?? '');
        $path = $url['path'] ?? '';
        parse_str($url['query'] ?? '', $query);
        if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'www.youtube-nocookie.com'], true)) {
            $id = $host === 'youtu.be' ? trim($path, '/') : ($path === '/watch' ? ($query['v'] ?? '') : preg_replace('~^/(?:embed|shorts)/~', '', $path));
            if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{11}$/D', $id)) {
                $this->invalid();
            }

            return ['url' => 'https://www.youtube.com/watch?v='.$id, 'provider' => 'youtube', 'embed' => 'https://www.youtube-nocookie.com/embed/'.$id];
        }
        if (in_array($host, ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'], true) && preg_match('~^/(?:video/)?([0-9]{5,12})/?$~D', $path, $m)) {
            return ['url' => 'https://vimeo.com/'.$m[1], 'provider' => 'vimeo', 'embed' => 'https://player.vimeo.com/video/'.$m[1]];
        }
        $allowed = app(OrganizerConfiguration::class)->read()['video_hosts'];
        if (in_array($host, $allowed, true) && preg_match('~\.(mp4|webm)$~i', $path)) {
            return ['url' => $value, 'provider' => 'file', 'embed' => $value];
        }
        $this->invalid();
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['video_url' => 'Usa un enlace HTTPS válido de YouTube, Vimeo o un proveedor autorizado, sin código HTML.']);
    }
}
