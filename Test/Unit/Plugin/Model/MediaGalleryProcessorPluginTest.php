<?php
/**
 * SyncEngine
 * Copyright (C) SyncEngine
 *
 * @license http://opensource.org/licenses/gpl-3.0.html GNU General Public License,version 3 (GPL-3.0)
 */

declare(strict_types=1);

namespace SyncEngine\Connector\Test\Unit\Plugin\Model;

use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Gallery\DeleteValidator;
use Magento\Catalog\Model\Product\Gallery\Processor;
use Magento\Catalog\Model\Product\Media\ConfigInterface;
use Magento\Catalog\Model\ProductRepository\MediaGalleryProcessor;
use Magento\Framework\Api\Data\ImageContentInterface;
use Magento\Framework\Api\Data\ImageContentInterfaceFactory;
use Magento\Framework\Api\ImageProcessorInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use PHPUnit\Framework\TestCase;
use SyncEngine\Connector\Helper\Data;
use SyncEngine\Connector\Plugin\Model\MediaGalleryProcessorPlugin;

class MediaGalleryProcessorPluginTest extends TestCase
{
    private string $mediaDir;
    private Data $data;
    private MediaGalleryProcessorPlugin $plugin;
    private ?ObjectManager $previousObjectManager = null;

    protected function setUp(): void
    {
        $this->mediaDir = sys_get_temp_dir() . '/se-media-' . bin2hex(random_bytes(4));
        mkdir($this->mediaDir . '/catalog/product/a', 0777, true);

        $this->data = $this->createStub(Data::class);
        $this->data->method('isMediaGalleryApiEnabled')->willReturn(false);
        $this->data->method('isMediaGalleryApiSkipUnchangedEnabled')->willReturn(true);

        $mediaConfig = $this->createStub(ConfigInterface::class);
        $mediaConfig->method('getMediaPath')->willReturnCallback(fn ($file) => 'catalog/product/' . ltrim((string) $file, '/'));

        $mediaRead = $this->createStub(ReadInterface::class);
        $mediaRead->method('getAbsolutePath')->willReturnCallback(fn ($path) => $this->mediaDir . '/' . $path);

        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryRead')->willReturn($mediaRead);

        $services = [
            Data::class => $this->data,
            ConfigInterface::class => $mediaConfig,
            Filesystem::class => $filesystem,
        ];
        $objectManager = $this->createStub(ObjectManager::class);
        $objectManager->method('get')->willReturnCallback(fn ($class) => $services[$class] ?? null);

        try {
            $this->previousObjectManager = ObjectManager::getInstance();
        } catch (\RuntimeException) {
            $this->previousObjectManager = null;
        }
        ObjectManager::setInstance($objectManager);

        $this->plugin = new MediaGalleryProcessorPlugin(
            $this->createStub(Processor::class),
            $this->createStub(ImageContentInterfaceFactory::class),
            $this->createStub(ImageProcessorInterface::class),
            $this->createStub(DeleteValidator::class)
        );
    }

    protected function tearDown(): void
    {
        if ($this->previousObjectManager) {
            ObjectManager::setInstance($this->previousObjectManager);
        }
        foreach (glob($this->mediaDir . '/catalog/product/a/*') as $file) {
            unlink($file);
        }
        rmdir($this->mediaDir . '/catalog/product/a');
        rmdir($this->mediaDir . '/catalog/product');
        rmdir($this->mediaDir . '/catalog');
        rmdir($this->mediaDir);
    }

    public function testFingerprintOfBase64Data(): void
    {
        $this->assertSame(
            ['size' => 5, 'hash' => hash('sha256', 'image')],
            $this->plugin->getImageDataFingerprint(base64_encode('image'))
        );
        $this->assertNull($this->plugin->getImageDataFingerprint('not base64!'));
        $this->assertNull($this->plugin->getImageDataFingerprint(''));
    }

    public function testFingerprintOfExistingFileReadsOnlyTheSize(): void
    {
        $this->writeFile('/a/one.png', 'first image');

        $this->assertSame(
            ['size' => 11, 'hash' => null, 'path' => $this->mediaDir . '/catalog/product/a/one.png'],
            $this->plugin->fetchProductImageFingerprint($this->existingEntry(1, '/a/one.png'))
        );
    }

    public function testFingerprintOfExistingEntryWithContentUsesTheContent(): void
    {
        $content = $this->createStub(ImageContentInterface::class);
        $content->method('getBase64EncodedData')->willReturn(base64_encode('in memory'));

        $this->assertSame(
            ['size' => 9, 'hash' => hash('sha256', 'in memory')],
            $this->plugin->fetchProductImageFingerprint($this->existingEntry(1, '/a/not-on-disk.png', $content))
        );
    }

    public function testFingerprintOfUnloadableEntryIsNull(): void
    {
        $this->writeFile('/a/empty.png', '');

        $this->assertNull($this->plugin->fetchProductImageFingerprint($this->existingEntry(1, '/a/missing.png')));
        $this->assertNull($this->plugin->fetchProductImageFingerprint($this->existingEntry(2, '/a/empty.png')));
        $this->assertNull($this->plugin->fetchProductImageFingerprint($this->existingEntry(3, null)));
    }

    public function testMatchHashesTheFileOnlyWhenSizesAreEqual(): void
    {
        $this->writeFile('/a/one.png', 'first image');
        $existing = $this->plugin->fetchProductImageFingerprint($this->existingEntry(1, '/a/one.png'));

        $this->assertFalse($this->plugin->imageFingerprintsMatch($this->fingerprint('other size'), $existing));
        $this->assertNull($existing['hash'], 'A different size must not read the file');

        $this->assertFalse($this->plugin->imageFingerprintsMatch($this->fingerprint('other image'), $existing));
        $this->assertSame(hash('sha256', 'first image'), $existing['hash'], 'The file hash is kept for the next comparison');

        $this->assertTrue($this->plugin->imageFingerprintsMatch($this->fingerprint('first image'), $existing));
    }

    public function testMatchFailsWhenTheFileDisappearsBeforeHashing(): void
    {
        $this->writeFile('/a/one.png', 'first image');
        $existing = $this->plugin->fetchProductImageFingerprint($this->existingEntry(1, '/a/one.png'));
        unlink($this->mediaDir . '/catalog/product/a/one.png');

        $this->assertFalse($this->plugin->imageFingerprintsMatch($this->fingerprint('first image'), $existing));
    }

    public function testSameImageAsExistingEntryKeepsTheExistingFile(): void
    {
        $this->writeFile('/a/one.png', 'first image');
        $this->writeFile('/a/two.png', 'second image');

        $result = $this->process(
            [$this->existingEntry(10, '/a/one.png'), $this->existingEntry(20, '/a/two.png')],
            [$this->newEntry('second image')]
        );

        $this->assertCount(1, $result);
        $this->assertArrayNotHasKey('content', $result[0]);
        $this->assertSame(20, $result[0]['value_id']);
        $this->assertSame('/a/two.png', $result[0]['file']);
    }

    public function testDifferentImageWithEqualSizeIsUploaded(): void
    {
        $this->writeFile('/a/one.png', 'first image');

        $result = $this->process([$this->existingEntry(10, '/a/one.png')], [$this->newEntry('other image', 10)]);

        $this->assertSame(base64_encode('other image'), $result[0]['content']['data'][ImageContentInterface::BASE64_ENCODED_DATA]);
        $this->assertArrayNotHasKey('value_id', $result[0], 'A new image cannot keep the value ID of another image');
    }

    public function testMissingExistingFileDoesNotBlockTheUpload(): void
    {
        $this->writeFile('/a/two.png', 'second image');

        $result = $this->process(
            [$this->existingEntry(10, '/a/missing.png'), $this->existingEntry(20, '/a/two.png')],
            [$this->newEntry('new image')]
        );

        $this->assertSame(base64_encode('new image'), $result[0]['content']['data'][ImageContentInterface::BASE64_ENCODED_DATA]);
    }

    public function testSecondCopyOfAnExistingImageIsDropped(): void
    {
        $this->writeFile('/a/one.png', 'first image');

        $result = $this->process(
            [$this->existingEntry(10, '/a/one.png')],
            [['value_id' => 10, 'file' => '/a/one.png'], $this->newEntry('first image')]
        );

        $this->assertSame([['value_id' => 10, 'file' => '/a/one.png']], array_values($result));
    }

    public function testEntriesAreUnchangedWhenTheOptionIsOff(): void
    {
        $data = $this->createStub(Data::class);
        $data->method('isMediaGalleryApiSkipUnchangedEnabled')->willReturn(false);
        $property = new \ReflectionProperty(MediaGalleryProcessorPlugin::class, 'syncengineData');
        $property->setValue($this->plugin, $data);
        $this->writeFile('/a/one.png', 'first image');

        $input = [$this->newEntry('first image')];
        $this->assertSame($input, $this->process([$this->existingEntry(10, '/a/one.png')], $input));
    }

    private function process(array $existingEntries, array $input): array
    {
        $product = $this->createStub(ProductInterface::class);
        $product->method('getMediaGalleryEntries')->willReturn($existingEntries);

        $passed = null;
        $this->plugin->aroundProcessMediaGallery(
            $this->createStub(MediaGalleryProcessor::class),
            function ($product, $entries) use (&$passed) {
                $passed = $entries;
            },
            $product,
            $input
        );

        return $passed;
    }

    private function existingEntry(int $id, ?string $file, ?ImageContentInterface $content = null): ProductAttributeMediaGalleryEntryInterface
    {
        $entry = $this->createStub(ProductAttributeMediaGalleryEntryInterface::class);
        $entry->method('getId')->willReturn($id);
        $entry->method('getFile')->willReturn($file);
        $entry->method('getContent')->willReturn($content);

        return $entry;
    }

    private function newEntry(string $image, ?int $valueId = null): array
    {
        $entry = [
            'media_type' => 'image',
            'content' => ['data' => [
                ImageContentInterface::BASE64_ENCODED_DATA => base64_encode($image),
                ImageContentInterface::TYPE => 'image/png',
                ImageContentInterface::NAME => 'new.png',
            ]],
        ];
        if ($valueId) {
            $entry['value_id'] = $valueId;
        }

        return $entry;
    }

    private function fingerprint(string $image): array
    {
        return ['size' => strlen($image), 'hash' => hash('sha256', $image)];
    }

    private function writeFile(string $file, string $contents): void
    {
        file_put_contents($this->mediaDir . '/catalog/product' . $file, $contents);
    }
}
