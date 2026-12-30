<?php

declare(strict_types=1);

namespace Shel\Neos\ResourceImportPreprocessor\Tests\Functional;

use Imagine\Gd\Imagine;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shel\Neos\ResourceImportPreprocessor\Processor\ResizeImageResourceProcessor;

class ResizeImageResourceProcessorTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD extension is required for functional image tests');
        }

        $this->tempDir = sys_get_temp_dir() . '/import_preprocessor_func_test_' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir . '/*') as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }

    private function createProcessor(int $maxWidth = 1920, int $maxHeight = 1080): ResizeImageResourceProcessor
    {
        $processor = (new ResizeImageResourceProcessor())
            ->setOptions([
                'maxWidth' => $maxWidth,
                'maxHeight' => $maxHeight,
                'allowedMimeTypes' => ['image/png', 'image/jpeg', 'image/gif', 'image/webp'],
            ]);

        $reflection = new \ReflectionClass($processor);

        // Use GD Imagine for tests since vips might not be available in test environment
        $prop = $reflection->getProperty('imagineService');
        $prop->setValue($processor, new Imagine());

        $prop = $reflection->getProperty('systemLogger');
        $prop->setValue($processor, new NullLogger());

        return $processor;
    }

    private function createPngImage(int $width, int $height): string
    {
        $path = $this->tempDir . '/source.png';
        $image = imagecreatetruecolor($width, $height);
        $blue = imagecolorallocate($image, 0, 0, 255);
        imagefill($image, 0, 0, $blue);
        imagepng($image, $path);
        imagedestroy($image);
        return $path;
    }

    private function getImageDimensions(string $path): array
    {
        $info = @getimagesize($path);
        if ($info === false) {
            self::fail('Could not read image dimensions from: ' . $path);
        }
        return ['width' => $info[0], 'height' => $info[1]];
    }

    /**
     * @test
     */
    public function scalesDownLargePngImage(): void
    {
        $processor = $this->createProcessor();
        $path = $this->createPngImage(3840, 2160);

        $result = $processor->process($path);

        self::assertIsString($result);
        $dims = $this->getImageDimensions($result);

        self::assertLessThanOrEqual(1920, $dims['width']);
        self::assertLessThanOrEqual(1080, $dims['height']);
    }

    /**
     * @test
     */
    public function maintainsAspectRatioWhenScalingWidth(): void
    {
        $processor = $this->createProcessor();
        $path = $this->createPngImage(3840, 1920);

        $result = $processor->process($path);

        self::assertIsString($result);
        $dims = $this->getImageDimensions($result);

        $ratio = $dims['width'] / $dims['height'];
        self::assertEqualsWithDelta(2.0, $ratio, 0.01);
    }

    /**
     * @test
     */
    public function returnsSourceUnchangedWhenWithinBounds(): void
    {
        $processor = $this->createProcessor();
        $path = $this->createPngImage(800, 600);

        $result = $processor->process($path);

        self::assertSame($path, $result);
    }

    /**
     * @test
     */
    public function returnsSourceUnchangedForNonImageFile(): void
    {
        $processor = $this->createProcessor();

        $path = $this->tempDir . '/document.pdf';
        file_put_contents($path, '%PDF-1.4 fake content');

        $result = $processor->process($path);

        self::assertSame(false, $result);
    }

    /**
     * @test
     */
    public function returnsSourceUnchangedForSvgFile(): void
    {
        $processor = $this->createProcessor();

        $path = $this->tempDir . '/vector.svg';
        file_put_contents($path, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="5000" height="5000"><rect width="5000" height="5000" fill="red"/></svg>');

        $result = $processor->process($path);

        self::assertSame(false, $result);
    }

    /**
     * @test
     */
    public function processesJpegImage(): void
    {
        $processor = $this->createProcessor();

        $path = $this->tempDir . '/source.jpg';
        $image = imagecreatetruecolor(3840, 2160);
        $red = imagecolorallocate($image, 255, 0, 0);
        imagefill($image, 0, 0, $red);
        imagejpeg($image, $path, 85);
        imagedestroy($image);

        $result = $processor->process($path);

        self::assertIsString($result);
        $dims = $this->getImageDimensions($result);

        self::assertLessThanOrEqual(1920, $dims['width']);
        self::assertLessThanOrEqual(1080, $dims['height']);
    }

    /**
     * @test
     */
    public function cleansUpTempFilesAfterProcessing(): void
    {
        $processor = $this->createProcessor();
        $path = $this->createPngImage(3840, 2160);

        $processor->process($path);

        $tempFiles = glob($this->tempDir . '/Neos_Flow_ResourceImport_*');
        self::assertEmpty($tempFiles);
    }

    /**
     * Vips loads lazily from a memory mapped file, so writing the result to the source path truncated
     * the file while it was still being read and crashed PHP with SIGBUS.
     *
     * @test
     */
    public function scalesDownLargeJpegImageInPlaceWithVips(): void
    {
        if (!class_exists(\Imagine\Vips\Imagine::class) || !extension_loaded('ffi')) {
            self::markTestSkipped('The vips Imagine driver is required for this test');
        }
        $processor = $this->createProcessor();
        (new \ReflectionClass($processor))->getProperty('imagineService')
            ->setValue($processor, new \Imagine\Vips\Imagine());

        $path = $this->tempDir . '/source.jpg';
        $image = imagecreatetruecolor(3840, 2160);
        for ($x = 0; $x < 3840; $x += 7) {
            imageline($image, $x, 0, 3840 - $x, 2160, imagecolorallocate($image, $x % 256, 128, 255 - $x % 256));
        }
        imagejpeg($image, $path, 95);
        imagedestroy($image);

        $result = $processor->process($path);

        self::assertSame($path, $result);
        self::assertSame(['width' => 1920, 'height' => 1080], $this->getImageDimensions($result));
        self::assertSame([$path], glob($this->tempDir . '/*'));
    }

    /**
     * @test
     */
    public function scalesExactlyToMaxDimensions(): void
    {
        $processor = $this->createProcessor(100, 100);
        $path = $this->createPngImage(200, 200);

        $result = $processor->process($path);

        self::assertIsString($result);
        $dims = $this->getImageDimensions($result);

        self::assertSame(100, $dims['width']);
        self::assertSame(100, $dims['height']);
    }

    /**
     * @test
     */
    public function respectsAllowedMimeTypesConfiguration(): void
    {
        $processor = (new ResizeImageResourceProcessor())
            ->setOptions([
                'maxWidth' => 1920,
                'maxHeight' => 1080,
                'allowedMimeTypes' => ['image/jpeg'],
            ]);

        $reflection = new \ReflectionClass($processor);

        $prop = $reflection->getProperty('imagineService');
        $prop->setValue($processor, new Imagine());

        $prop = $reflection->getProperty('systemLogger');
        $prop->setValue($processor, new NullLogger());

        $path = $this->createPngImage(3840, 2160);
        $result = $processor->process($path);

        // PNG is not in allowedMimeTypes, so image should be returned unchanged
        self::assertSame($path, $result);
    }
}
