<?php

namespace Pantono\Images\Tests;

use Pantono\Hydrator\Hydrator;
use Pantono\Images\Images;
use Pantono\Images\Model\Image;
use Pantono\Images\Model\ImageSize;
use Pantono\Images\Model\ImageSizeType;
use Pantono\Images\Repository\ImagesRepository;
use Pantono\Storage\FileStorage;
use Pantono\Storage\Model\StoredFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class ImagesTest extends TestCase
{
    /**
     * @var string[]
     */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    public function testPerformResizeUsesOutputTypeForExtensionAndFormat(): void
    {
        $sourcePath = $this->createImage('png');
        $images = $this->createImages();

        $resizedPath = $images->performResize($sourcePath, 10, 12, false, 'jpeg');
        $this->files[] = $resizedPath;

        $this->assertStringEndsWith('.jpeg', $resizedPath);
        $this->assertSame('JPEG', (new \Imagick($resizedPath))->getImageFormat());
    }

    public function testPerformResizeUsesCompressionFactor(): void
    {
        $sourcePath = $this->createImage('png');
        $images = $this->createImages();

        $smallPath = $images->performResize($sourcePath, 10, 12, false, 'webp', 10);
        $largePath = $images->performResize($sourcePath, 11, 12, false, 'webp', 90);
        $this->files[] = $smallPath;
        $this->files[] = $largePath;

        $this->assertLessThan(filesize($largePath), filesize($smallPath));
    }

    public function testPerformResizeRejectsInvalidCompressionFactor(): void
    {
        $sourcePath = $this->createImage('png');
        $images = $this->createImages();

        $this->expectException(\InvalidArgumentException::class);

        $images->performResize($sourcePath, 10, 12, false, 'webp', 101);
    }

    public function testPerformResizeRejectsInvalidOutputType(): void
    {
        $sourcePath = $this->createImage('png');
        $images = $this->createImages();

        $this->expectException(\InvalidArgumentException::class);

        $images->performResize($sourcePath, 10, 12, false, 'bmp');
    }

    public function testCreateSizeForImageUsesImageSizeTypeOutputType(): void
    {
        $sourcePath = $this->createImage('png');
        $sourceContents = file_get_contents($sourcePath);
        if ($sourceContents === false) {
            throw new \RuntimeException('Unable to read temporary image');
        }

        $sourceFile = new StoredFile();
        $sourceFile->setFilename(basename($sourcePath));
        $sourceFile->setFileData($sourceContents);

        $image = new Image();
        $image->setId(123);
        $image->setFile($sourceFile);
        $image->setSizes([]);

        $type = new ImageSizeType();
        $type->setId(456);
        $type->setWidth(10);
        $type->setHeight(12);
        $type->setBestFit(false);
        $type->setOutputType('jpeg');
        $type->setCompressionFactor(75);

        $repository = $this->createMock(ImagesRepository::class);
        $repository->expects($this->once())
            ->method('saveImageSize')
            ->with($this->isInstanceOf(ImageSize::class));

        $fileStorage = $this->createMock(FileStorage::class);
        $fileStorage->expects($this->once())
            ->method('uploadFile')
            ->with($this->stringEndsWith('.jpeg'), $this->callback(function (string $contents): bool {
                $image = new \Imagick();
                $image->readImageBlob($contents);
                return $image->getImageFormat() === 'JPEG' && $image->getImageCompressionQuality() === 75;
            }))
            ->willReturn(new StoredFile());

        $images = new Images(
            $repository,
            $this->createStub(Hydrator::class),
            $this->createStub(EventDispatcher::class),
            $fileStorage
        );

        $imageSize = $images->createSizeForImage($image, $type);

        $this->files[] = sys_get_temp_dir() . DIRECTORY_SEPARATOR . '10x12-' . pathinfo($sourcePath, PATHINFO_FILENAME) . '.jpeg';

        $this->assertSame(10, $imageSize->getWidth());
        $this->assertSame(12, $imageSize->getHeight());
    }

    private function createImages(): Images
    {
        return new Images(
            $this->createStub(ImagesRepository::class),
            $this->createStub(Hydrator::class),
            $this->createStub(EventDispatcher::class),
            $this->createStub(FileStorage::class)
        );
    }

    private function createImage(string $format): string
    {
        $path = tempnam(sys_get_temp_dir(), 'image-test-');
        if ($path === false) {
            throw new \RuntimeException('Unable to create temporary image');
        }
        unlink($path);
        $path .= '.' . $format;
        $this->files[] = $path;

        $image = new \Imagick();
        $image->newImage(20, 20, 'white');
        for ($x = 0; $x < 20; $x++) {
            for ($y = 0; $y < 20; $y++) {
                $image->setImagePixelColor($x, $y, sprintf('rgb(%d, %d, %d)', ($x * 13) % 255, ($y * 17) % 255, (($x + $y) * 19) % 255));
            }
        }
        $image->setImageFormat($format);
        $image->writeImage($path);

        return $path;
    }
}