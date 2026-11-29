<?php

namespace App\Data;

use Throwable;

/**
 * Small copies of the library's pictures, so a grid of them does not download every original.
 *
 * A copy is made the first time it is asked for and kept in the cache folder, named by the file's id and the time the file
 * last changed. It needs the GD extension. Whenever there is no copy to give, the caller serves the original.
 */
final class Thumbnails
{
    /**
     * The most pixels the longest side of a copy has.
     */
    public const SIDE = 400;

    /**
     * The types that are made smaller, and the extension of their copies. An SVG has no pixels to resize.
     */
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    private readonly string $folder;

    public function __construct(?string $folder = null, private readonly ?bool $gd = null)
    {
        $this->folder = rtrim($folder ?? WRITEPATH . 'cache' . DIRECTORY_SEPARATOR . 'thumbs', '/\\') . DIRECTORY_SEPARATOR;
    }

    /**
     * The copy of a file, made now when there is none, or null when the original is the one to serve.
     *
     * @param array<string, mixed> $file   Its row.
     * @param string               $source Its place on the disk.
     */
    public function of(array $file, string $source): ?string
    {
        $extension = self::TYPES[(string) ($file['mime'] ?? '')] ?? null;
        // GD can be built without some formats, JPEG among them, and then reads none of those.
        if ($extension === null || ! ($this->gd ?? extension_loaded('gd')) || ! function_exists('imagecreatefrom' . ($extension === 'jpg' ? 'jpeg' : $extension))) {
            return null;
        }

        $copy = $this->folder . (int) $file['id'] . '-' . (int) filemtime($source) . '.' . $extension;
        if (is_file($copy)) {
            return $copy;
        }

        $size = @getimagesize($source);
        if ($size === false || max($size[0], $size[1]) <= self::SIDE || ! self::fitsInMemory($size[0], $size[1])) {
            return null;
        }

        return $this->make($source, $copy, $extension);
    }

    /**
     * Delete every copy of a file.
     */
    public function forget(int $id): void
    {
        foreach (glob($this->folder . $id . '-*') ?: [] as $copy) {
            @unlink($copy);
        }
    }

    private function make(string $source, string $copy, string $extension): ?string
    {
        if (! is_dir($this->folder) && ! @mkdir($this->folder, 0755, true) && ! is_dir($this->folder)) {
            return null;
        }

        // Written beside its place and moved there, so a request that arrives meanwhile never reads half a picture.
        $work    = $this->folder . 'work-' . bin2hex(random_bytes(8));
        $part    = $work . '.' . $extension;
        $upright = $work . '-upright.' . $extension;

        try {
            $image = service('image', 'gd', null, false)->withFile($source);

            // A phone often stores a photo sideways with a note to turn it. The copy loses the note, so it is turned first,
            // and saved, because the resize reads the size from a file.
            $turn = $extension === 'jpg' ? (int) $image->getEXIF('Orientation', true) : 0;
            if ($turn > 1) {
                $image->reorient(true)->save($upright);
                $image = $image->withFile($upright);
            }
            // The resize would paint the clear parts of a GIF in whatever colour they hide, so they are made white.
            if ($extension === 'gif') {
                $image->flatten(255, 255, 255);
            }

            $image->resize(self::SIDE, self::SIDE, true)->save($part, 85);

            return @rename($part, $copy) || is_file($copy) ? $copy : null;
        } catch (Throwable $e) {
            log_message('warning', 'No small copy could be made of {source}. {reason}', ['source' => basename($source), 'reason' => $e->getMessage()]);

            return null;
        } finally {
            foreach ([$part, $upright] as $left) {
                if (is_file($left)) {
                    @unlink($left);
                }
            }
        }
    }

    /**
     * Whether GD can open a picture of this size without running out of memory, which would end the request with an error
     * that cannot be caught. A pixel takes four bytes, and a picture that is turned is held twice.
     */
    private static function fitsInMemory(int $width, int $height): bool
    {
        $limit = Files::bytesOf((string) ini_get('memory_limit'));

        return $limit <= 0 || $width * $height * 10 < $limit - memory_get_usage();
    }
}
