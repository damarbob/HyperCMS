<?php

use App\Data\Thumbnails;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The small copies of the library's pictures.
 *
 * @internal
 */
final class ThumbnailsTest extends CIUnitTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD is not loaded.');
        }
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hyper_thumbs_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) {
            foreach ([...glob($this->dir . '/cache/*') ?: [], ...glob($this->dir . '/*') ?: []] as $path) {
                is_dir($path) ? rmdir($path) : unlink($path);
            }
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function testALargePictureGetsASmallerCopyOfTheSameType(): void
    {
        $thumbs = new Thumbnails($this->dir . '/cache');

        foreach (['jpeg' => 'jpg', 'png' => 'png', 'gif' => 'gif', 'webp' => 'webp'] as $type => $extension) {
            if (! function_exists('image' . $type)) {
                continue;
            }
            $source = $this->picture($type, 1200, 600);
            $copy   = $thumbs->of(['id' => 7, 'mime' => 'image/' . $type], $source);

            $this->assertNotNull($copy, $type);
            $this->assertStringEndsWith('.' . $extension, $copy);
            [$width, $height] = getimagesize($copy);
            $this->assertSame([400, 200], [$width, $height], $type);
            $this->assertSame('image/' . $type, getimagesize($copy)['mime']);
            $this->assertSame($copy, $thumbs->of(['id' => 7, 'mime' => 'image/' . $type], $source), 'The second ask is answered by the same file.');
        }
    }

    public function testATallPictureIsBoundedByItsHeight(): void
    {
        $copy = (new Thumbnails($this->dir . '/cache'))->of(['id' => 1, 'mime' => 'image/png'], $this->picture('png', 500, 1000));

        $this->assertSame([200, 400], array_slice(getimagesize((string) $copy), 0, 2));
    }

    public function testClearPartsStayClearInAPng(): void
    {
        foreach ([true, false] as $trueColor) {
            $source = $this->dir . '/clear-' . (int) $trueColor . '.png';
            $image  = $trueColor ? imagecreatetruecolor(800, 800) : imagecreate(800, 800);
            if ($trueColor) {
                imagealphablending($image, false);
                imagesavealpha($image, true);
                imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
            } else {
                imagecolortransparent($image, imagecolorallocate($image, 0, 0, 0));
            }
            imagepng($image, $source);

            $copy  = (new Thumbnails($this->dir . '/cache'))->of(['id' => 2 + (int) $trueColor, 'mime' => 'image/png'], $source);
            $small = imagecreatefrompng((string) $copy);
            $pixel = imagecolorsforindex($small, imagecolorat($small, 10, 10));

            $this->assertSame(127, $pixel['alpha'], $trueColor ? 'true colour' : 'palette');
        }
    }

    public function testTheOriginalIsServedWhenThereIsNothingToGain(): void
    {
        $large = $this->picture('png', 900, 900);

        $this->assertNull((new Thumbnails($this->dir . '/cache'))->of(['id' => 3, 'mime' => 'image/png'], $this->picture('png', 400, 100)), 'Already small.');
        $this->assertNull((new Thumbnails($this->dir . '/cache'))->of(['id' => 3, 'mime' => 'image/svg+xml'], $large), 'Not a type that is resized.');
        $this->assertNull((new Thumbnails($this->dir . '/cache', false))->of(['id' => 3, 'mime' => 'image/png'], $large), 'Without GD.');

        $broken = $this->dir . '/broken.jpg';
        file_put_contents($broken, 'not a picture');
        $this->assertNull((new Thumbnails($this->dir . '/cache'))->of(['id' => 4, 'mime' => 'image/jpeg'], $broken));
    }

    public function testForgettingAFileDeletesItsCopiesOnly(): void
    {
        $thumbs = new Thumbnails($this->dir . '/cache');
        $source = $this->picture('png', 900, 900);
        $one    = (string) $thumbs->of(['id' => 1, 'mime' => 'image/png'], $source);
        $eleven = (string) $thumbs->of(['id' => 11, 'mime' => 'image/png'], $source);

        $thumbs->forget(1);

        $this->assertFileDoesNotExist($one);
        $this->assertFileExists($eleven);
    }

    private function picture(string $type, int $width, int $height): string
    {
        $path  = $this->dir . DIRECTORY_SEPARATOR . $width . 'x' . $height . '.' . $type;
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 40, 40));
        ('image' . $type)($image, $path);

        return $path;
    }
}
