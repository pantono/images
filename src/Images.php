<?php

namespace Pantono\Images;

use Pantono\Images\Repository\ImagesRepository;
use Pantono\Hydrator\Hydrator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Pantono\Storage\FileStorage;
use League\Flysystem\Visibility;
use Pantono\Images\Model\Image;
use Pantono\Images\Exception\ImageFilePathDoesNotExist;
use Pantono\Images\Exception\UnableToLoadImageData;
use Pantono\Images\Event\PreImageSaveEvent;
use Pantono\Images\Event\PostImageSaveEvent;
use Pantono\Images\Model\ImageSizeType;
use Pantono\Images\Model\ImageSize;
use Imagick;
use Pantono\Images\Exception\ImageMustByCreatedFirst;
use Pantono\Storage\Model\StoredFile;
use Pantono\Images\Event\PreImageSizeSaveEvent;
use Pantono\Images\Event\PostImageSizeSaveEvent;

class Images
{
    private const VALID_OUTPUT_TYPES = ['jpeg', 'png', 'gif', 'avif', 'webp'];

    private ImagesRepository $repository;
    private Hydrator $hydrator;
    private EventDispatcher $dispatcher;
    private FileStorage $fileStorage;

    public function __construct(ImagesRepository $repository, Hydrator $hydrator, EventDispatcher $dispatcher, FileStorage $fileStorage)
    {
        $this->repository = $repository;
        $this->hydrator = $hydrator;
        $this->dispatcher = $dispatcher;
        $this->fileStorage = $fileStorage;
    }

    public function getImageById(int $id): ?Image
    {
        return $this->hydrator->hydrateCached('image_' . $id, Image::class, function () use ($id) {
            return $this->repository->getImageById($id);
        });
    }

    public function uploadNewImageFromString(string $imageData, string $filename, bool $reencode = true): Image
    {
        if ($reencode) {
            $imageData = $this->reencodeImage($imageData);
        }
        $path = $this->createTemporaryFile();
        try {
            $this->writeTemporaryFile($path, $imageData);
            return $this->uploadImageFromPath($path, $filename);
        } finally {
            unlink($path);
        }
    }

    public function uploadImageFromPath(string $imagePath, ?string $filename = null): Image
    {
        if (!file_exists($imagePath)) {
            throw new ImageFilePathDoesNotExist('Path does not exist');
        }
        if ($filename === null) {
            $filename = basename($imagePath);
        }
        $fileData = file_get_contents($imagePath);
        if ($fileData === false) {
            throw new UnableToLoadImageData('Unable to load image data');
        }
        $mime = $this->detectMimeType($imagePath);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif', 'image/heic' => 'heic', 'image/heif' => 'heif'];
        if ($mime === null || !isset($extensions[$mime])) {
            throw new UnableToLoadImageData('Unsupported image type');
        }
        $size = $this->getImageSizeFromFile($imagePath);
        $safeFilename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
        $file = $this->fileStorage->uploadFile($safeFilename, $fileData, true, Visibility::PUBLIC);
        $originalFilename = basename(str_replace('\\', '/', $filename));
        $originalFilename = preg_replace('/[\x00-\x1f\x7f]/', '', $originalFilename) ?? '';
        $file->setOriginalFilename(mb_strcut(trim($originalFilename), 0, 255, 'UTF-8'));
        $this->fileStorage->saveFile($file);
        $image = new Image();
        $image->setFile($file);
        $image->setDateCreated(new \DateTimeImmutable());
        $image->setDeleted(false);
        $image->setWidth($size['width']);
        $image->setHeight($size['height']);
        $image->setMimeType($mime);
        $this->saveImage($image);
        return $image;
    }

    public function createImageFromStoredFile(StoredFile $file): Image
    {
        $this->fileStorage->hydrateFileData($file);
        if (empty($file->getFileData())) {
            throw new \RuntimeException('File is not an image');
        }
        $path = $this->createTemporaryFile();
        try {
            $this->writeTemporaryFile($path, $file->getFileData());
            $image = new Image();
            $image->setFile($file);
            $image->setDateCreated(new \DateTimeImmutable());
            $image->setDeleted(false);
            $mime = $this->detectMimeType($path);
            $size = $this->getImageSizeFromFile($path);
            $image->setWidth($size['width']);
            $image->setHeight($size['height']);
            if ($mime) {
                $image->setMimeType($mime);
            }
            $this->saveImage($image);
            return $image;
        } finally {
            unlink($path);
        }
    }

    private function createTemporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        if ($path === false) {
            throw new \RuntimeException('Unable to create temporary image');
        }
        return $path;
    }

    private function writeTemporaryFile(string $path, string $data): void
    {
        if (file_put_contents($path, $data) !== strlen($data)) {
            throw new \RuntimeException('Unable to write temporary image');
        }
    }

    private function reencodeImage(string $data): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
        $formats = ['image/jpeg' => 'jpeg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'jpeg', 'image/heic' => 'jpeg', 'image/heif' => 'jpeg'];
        if (!isset($formats[$mime])) {
            throw new UnableToLoadImageData('Unsupported image type');
        }
        $probe = new Imagick();
        $probe->pingImageBlob($data);
        foreach ($probe as $frame) {
            if ($frame->getImageWidth() > 10000 || $frame->getImageHeight() > 10000 || $frame->getImageWidth() * $frame->getImageHeight() > 40000000) {
                throw new UnableToLoadImageData('Image dimensions exceed the allowed limit');
            }
        }
        $image = new Imagick();
        $image->readImageBlob($data);
        foreach ($image as $frame) {
            $frame->autoOrient();
            $frame->stripImage();
            $frame->setImageFormat($formats[$mime]);
        }
        return $image->getImagesBlob();
    }

    public function saveImage(Image $image): void
    {
        $previous = $image->getId() ? $this->getImageById($image->getId()) : null;

        $event = new PreImageSaveEvent();
        $event->setPrevious($previous);
        $event->setCurrent($image);
        $this->dispatcher->dispatch($event);

        $this->repository->saveModel($image);

        $event = new PostImageSaveEvent();
        $event->setCurrent($image);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function saveImageSize(ImageSize $size): void
    {
        $previous = $size->getId() ? $this->getImageSizeById($size->getId()) : null;

        $event = new PreImageSizeSaveEvent();
        $event->setPrevious($previous);
        $event->setCurrent($size);
        $this->dispatcher->dispatch($event);

        $this->repository->saveImageSize($size);

        $event = new PostImageSizeSaveEvent();
        $event->setCurrent($size);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function createSizeForImage(Image $image, ImageSizeType $imageSizeType): ImageSize
    {
        if ($image->getId() === null) {
            throw new ImageMustByCreatedFirst('Image must be saved before creating a new size');
        }
        foreach ($image->getSizes() as $size) {
            if ($size->getType()->getId() === $imageSizeType->getId()) {
                $this->repository->deleteImageSize($size);
            }
        }
        $imageSize = new ImageSize();
        $imageSize->setImageId($image->getId());
        $imageSize->setType($imageSizeType);
        $imageSize->setDateCreated(new \DateTimeImmutable());
        if (!$image->getFile()) {
            throw new \RuntimeException('Image file is not set');
        }
        if (!$image->getFile()->getFileData()) {
            $this->fileStorage->hydrateFileData($image->getFile());
        }
        $fileData = $image->getFile()->getFileData();
        if ($fileData === null || $fileData === '') {
            throw new UnableToLoadImageData('Unable to load image data for resize');
        }
        $path = $this->createTemporaryFile();
        $newPath = null;
        try {
            $this->writeTemporaryFile($path, $fileData);
            $format = $imageSizeType->getOutputType();
            if ($format === null) {
                $info = getimagesize($path);
                $format = match ($info['mime'] ?? '') {
                    'image/jpeg' => 'jpeg', 'image/png' => 'png', 'image/gif' => 'gif',
                    'image/webp' => 'webp', 'image/avif' => 'avif',
                    default => throw new UnableToLoadImageData('Unsupported image type for resize')
                };
            }
            $newPath = $this->performResize($path, $imageSizeType->getWidth(), $imageSizeType->getHeight(), $imageSizeType->isBestFit(), $format, $imageSizeType->getCompressionFactor());
            $contents = file_get_contents($newPath);
            if ($contents === false) {
                throw new UnableToLoadImageData('Unable to load image data for resize');
            }
            $size = $this->getImageSizeFromFile($newPath);
            $width = $size['width'];
            $height = $size['height'];
            $imageSize->setWidth($width);
            $imageSize->setHeight($height);
            $file = $this->fileStorage->uploadFile(bin2hex(random_bytes(16)) . '.' . $format, $contents);
            $imageSize->setFile($file);
            $this->saveImageSize($imageSize);
            return $imageSize;
        } finally {
            unlink($path);
            if ($newPath !== null && file_exists($newPath)) {
                unlink($newPath);
            }
        }
    }

    public function performResize(string $sourcePath, int $newWidth, int $newHeight, bool $bestFit = false, ?string $outputType = null, ?int $compressionFactor = null): string
    {
        if (!file_exists($sourcePath)) {
            throw new ImageFilePathDoesNotExist('Image path does not exist for resize');
        }
        $info = getimagesize($sourcePath);
        if ($info === false) {
            throw new UnableToLoadImageData('Unable to read image information.');
        }
        $dir = pathinfo($sourcePath, PATHINFO_DIRNAME);
        $file = pathinfo($sourcePath, PATHINFO_FILENAME);
        $ext = pathinfo($sourcePath, PATHINFO_EXTENSION);
        if ($outputType !== null) {
            $ext = strtolower($outputType);
            if (!in_array($ext, self::VALID_OUTPUT_TYPES, true)) {
                throw new \InvalidArgumentException('Invalid output type for resize');
            }
        }
        if ($compressionFactor !== null && ($compressionFactor < 0 || $compressionFactor > 100)) {
            throw new \InvalidArgumentException('Invalid compression factor for resize');
        }
        $path = $dir . DIRECTORY_SEPARATOR . $newWidth . 'x' . $newHeight . '-' . $file . '.' . $ext;
        $im = new \Imagick($sourcePath);
        $im->autoOrient();
        if ($bestFit) {
            $width = $im->getImageWidth();
            $height = $im->getImageHeight();
            $ratio = $width / $height;

            if ($newWidth / $newHeight > $ratio) {
                $newWidth = (int)($newHeight * $ratio);
            } else {
                $newHeight = (int)($newWidth / $ratio);
            }
        }
        $im->resizeImage($newWidth, $newHeight, Imagick::FILTER_LANCZOS, 1, $bestFit);
        if ($outputType !== null) {
            $im->setImageFormat($ext);
        }
        if ($compressionFactor !== null) {
            $im->setImageCompressionQuality($compressionFactor);
        }
        $im->writeImage($path);
        if (!file_exists($path)) {
            throw new \RuntimeException('Unable to write image size');
        }
        return $path;
    }

    private function detectMimeType(string $filename): ?string
    {
        $fInfo = finfo_open(FILEINFO_MIME_TYPE);
        if (!$fInfo) {
            return null;
        }
        return finfo_file($fInfo, $filename) ?: null;
    }

    /**
     * @return array{width: int, height: int}
     * @throws \ImagickException
     */
    private function getImageSizeFromFile(string $path): array
    {
        $im = new \Imagick($path);
        $im->autoOrient();
        return ['width' => $im->getImageWidth(), 'height' => $im->getImageHeight()];
    }

    public function getImageSizeById(int $id): ?ImageSize
    {
        return $this->hydrator->hydrateCached('image_size_' . $id, ImageSize::class, function () use ($id) {
            return $this->repository->getSizeById($id);
        });
    }

    public function getSizesForImage(Image $image): array
    {
        return $this->hydrator->hydrateSetCached('image_sizes_' . $image->getId(), ImageSize::class, function () use ($image) {
            return $this->repository->getSizesForImage($image);
        });
    }

    public function getSizeTypeById(int $id): ?ImageSizeType
    {
        return $this->hydrator->hydrateCached('image_size_type_' . $id, ImageSizeType::class, function () use ($id) {
            return $this->repository->getSizeTypeById($id);
        });
    }
}
