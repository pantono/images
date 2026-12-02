<?php

namespace Pantono\Images\Tests;

use Pantono\Hydrator\Hydrator;
use Pantono\Images\Images;
use Pantono\Images\Exception\UnableToLoadImageData;
use Pantono\Images\Repository\ImagesRepository;
use Pantono\Storage\FileStorage;
use Pantono\Storage\Model\StoredFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class SafeImageUploadTest extends TestCase
{
    public function testUploadUsesPrivateTemporaryPathAndCleansUpOnFailure(): void
    {
        $path = null;
        $images = $this->getMockBuilder(Images::class)
            ->setConstructorArgs([$this->createStub(ImagesRepository::class), $this->createStub(Hydrator::class), $this->createStub(EventDispatcher::class), $this->createStub(FileStorage::class)])
            ->onlyMethods(['uploadImageFromPath'])
            ->getMock();
        $images->expects($this->once())->method('uploadImageFromPath')->willReturnCallback(function (string $temporaryPath) use (&$path) {
            $path = $temporaryPath;
            throw new \RuntimeException('upload failed');
        });

        try {
            $images->uploadNewImageFromString('data', '../unsafe.png', false);
            $this->fail('Expected failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('upload failed', $exception->getMessage());
        }
        $this->assertNotNull($path);
        $this->assertSame(realpath(sys_get_temp_dir()), realpath(dirname($path)));
        $this->assertStringStartsWith('img', basename($path));
        $this->assertFileDoesNotExist($path);
    }

    public function testStoredFileWithTraversalNameIsNotWrittenToItsName(): void
    {
        $target = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'images-unsafe-' . bin2hex(random_bytes(8));
        $file = new StoredFile();
        $file->setFilename('../' . basename(sys_get_temp_dir()) . '/' . basename($target));
        $file->setFileData('not an image');
        $storage = $this->createStub(FileStorage::class);
        $images = new Images($this->createStub(ImagesRepository::class), $this->createStub(Hydrator::class), $this->createStub(EventDispatcher::class), $storage);

        try {
            $images->createImageFromStoredFile($file);
            $this->fail('Expected invalid image');
        } catch (\ImagickException $exception) {
            $this->assertFileDoesNotExist($target);
        }
    }

    public function testUploadReencodesAndUsesContentBasedRandomStorageName(): void
    {
        $source = new \Imagick();
        $source->newImage(3, 4, 'red', 'png');
        $source->setImageProperty('comment', 'private metadata');
        $input = $source->getImageBlob();
        $storage = $this->createMock(FileStorage::class);
        $storage->expects($this->once())->method('uploadFile')->with(
            $this->matchesRegularExpression('/^[a-f0-9]{32}\.png$/'),
            $this->callback(function (string $data): bool {
                $image = new \Imagick();
                $image->readImageBlob($data);
                return $image->getImageFormat() === 'PNG' && !$image->getImageProperty('comment');
            })
        )->willReturn(new StoredFile());
        $images = new Images($this->createStub(ImagesRepository::class), $this->createStub(Hydrator::class), $this->createStub(EventDispatcher::class), $storage);
        $image = $images->uploadNewImageFromString($input, '../../payload.php');
        $this->assertSame('image/png', $image->getMimeType());
        $this->assertSame(3, $image->getWidth());
        $this->assertSame(4, $image->getHeight());
    }

    public function testInvalidImageIsRejectedBeforeStorage(): void
    {
        $storage = $this->createMock(FileStorage::class);
        $storage->expects($this->never())->method('uploadFile');
        $images = new Images($this->createStub(ImagesRepository::class), $this->createStub(Hydrator::class), $this->createStub(EventDispatcher::class), $storage);
        $this->expectException(UnableToLoadImageData::class);
        $images->uploadNewImageFromString('not an image', 'image.png');
    }
}