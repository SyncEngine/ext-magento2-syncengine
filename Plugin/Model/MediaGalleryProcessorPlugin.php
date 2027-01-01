<?php
/**
 * SyncEngine
 * Copyright (C) SyncEngine
 *
 * NOTICE OF LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see http://opensource.org/licenses/gpl-3.0.html
 *
 * @category SyncEngine
 * @package SyncEngine_Connector
 * @copyright Copyright (c) SyncEngine
 * @license http://opensource.org/licenses/gpl-3.0.html GNU General Public License,version 3 (GPL-3.0)
 * @author Jory Hogeveen <info@syncengine.io>
 *
 * Concept of overwriting the MediaGalleryProcessor as a plugin taken from: Orangecat_MediaGalleryProcessor
 */

namespace SyncEngine\Connector\Plugin\Model;

use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Gallery\DeleteValidator;
use Magento\Catalog\Model\Product\Gallery\Processor;
use Magento\Catalog\Model\Product\Media\ConfigInterface;
use Magento\Catalog\Model\ProductRepository\MediaGalleryProcessor;
use Magento\Framework\Api\Data\ImageContentInterface;
use Magento\Framework\Api\Data\ImageContentInterfaceFactory;
use Magento\Framework\Api\ImageContentFactory;
use Magento\Framework\Api\ImageProcessorInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Filesystem;
use Magento\Framework\HTTP\Client\Curl;
use SyncEngine\Connector\Helper\Data;
use SyncEngine\Connector\Model\ImageUrlGuard;

class MediaGalleryProcessorPlugin extends MediaGalleryProcessor
{
    private Data $syncengineData;
    private ObjectManager $objectManager;
    private ConfigInterface $mediaConfig;
    private Filesystem $filesystem;

    public function __construct(
        Processor $processor,
        ImageContentInterfaceFactory $contentFactory,
        ImageProcessorInterface $imageProcessor,
        ?DeleteValidator $deleteValidator = null
    ) {
        // @todo Fixme, could not load with autowiring for some reason.
        $this->objectManager = ObjectManager::getInstance();
        $this->syncengineData = $this->objectManager->get(Data::class);

        parent::__construct($processor, $contentFactory, $imageProcessor, $deleteValidator);
    }

    public function _getFilesystem(): Filesystem
    {
        if ( ! isset( $this->filesystem ) ) {
            $this->filesystem = $this->objectManager->get( Filesystem::class );
        }
        return $this->filesystem;
    }

    public function _getProductMediaPath( $path ): string
    {
        if ( ! isset( $this->mediaConfig ) ) {
            $this->mediaConfig = $this->objectManager->get( ConfigInterface::class );
        }

        $dir = $this->_getFilesystem()->getDirectoryRead( DirectoryList::MEDIA );
        return $dir->getAbsolutePath( $this->mediaConfig->getMediaPath( $path ) );
    }

    /**
     * @return ImageContentInterface
     */
    public function _createImageContent()
    {
        $imageFactory = $this->objectManager->create( ImageContentFactory::class );
        return $imageFactory->create();
    }


    /**
     * Fix Magento 2 bug: Dots are not supported in filenames.
     * Report: https://github.com/magento/magento2/issues/39505
     */
    public function parseFilename( string $file ): string
    {
        $name      = pathinfo( $file, PATHINFO_FILENAME );
        $extension = pathinfo( $file, PATHINFO_EXTENSION );
        return str_replace( '.', '', $name ) . '.' . $extension;
    }

    /**
     * @param $url
     *
     * @return ImageContentInterface|null
     */
    public function fetchImageContentFromUrl( $url ): ?ImageContentInterface
    {
        if ( ! $this->syncengineData->isMediaGalleryApiPassUrlEnabled() ) {
            return null;
        }

        try {
            $resolve = $this->objectManager->get( ImageUrlGuard::class )->getResolveEntries(
                (string) $url,
                $this->syncengineData->getMediaGalleryApiUrlAllowedInternal()
            );
        } catch ( \DomainException $e ) {
            throw new InputException( __( 'SyncEngine: ' . $e->getMessage() . ': ' . $url ) );
        }

        $maxBytes = $this->syncengineData->getMediaGalleryApiUrlMaxBytes();
        $tooLarge = false;

        /** @var Curl $curl */
        $curl = $this->objectManager->create(Curl::class);
        $curl->setTimeout( $this->syncengineData->getMediaGalleryApiUrlTimeout() );
        $curl->setOption( CURLOPT_CONNECTTIMEOUT, $this->syncengineData->getMediaGalleryApiUrlConnectTimeout() );
        $curl->setOption( CURLOPT_FOLLOWLOCATION, false );
        $curl->setOption( CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS );
        // No proxy, also not from http_proxy/HTTPS_PROXY env vars: a proxy would resolve the host itself.
        $curl->setOption( CURLOPT_PROXY, '' );
        if ( $resolve ) {
            // Connect to the checked IPs only, so DNS cannot point the request elsewhere afterwards.
            $curl->setOption( CURLOPT_RESOLVE, $resolve );
        }
        $curl->setOption( CURLOPT_NOPROGRESS, false );
        $curl->setOption( CURLOPT_XFERINFOFUNCTION, static function ( $ch, $total, $downloaded ) use ( $maxBytes, &$tooLarge ) {
            // $total is the Content-Length when the server sends one, so oversized files stop before the body.
            if ( $total > $maxBytes || $downloaded > $maxBytes ) {
                $tooLarge = true;
                return 1;
            }
            return 0;
        } );

        try {
            $curl->get( $url );
        } catch ( \Exception $e ) {
            if ( $tooLarge ) {
                $maxMb = (int) round( $maxBytes / 1024 / 1024 );
                throw new InputException( __( 'SyncEngine: File too large (max ' . $maxMb . ' MB): ' . $url ) );
            }
            throw new InputException( __( 'SyncEngine: Could not fetch URL: ' . $url ) );
        }

        if ( 400 <= (int) $curl->getStatus() ) {
            throw new InputException( __( 'SyncEngine: URL not found: STATUS:' . $curl->getStatus() . ' | URL: ' . $url ) );
        }

        $mimeType = $this->getContentType( $curl->getHeaders() );

        if ( ! str_starts_with( $mimeType, 'image/' ) ) {
            throw new InputException( __( 'SyncEngine: URL not a file: ' . $url ) );
        }

        $name  = $this->parseFilename( $url );
        $image = base64_encode( $curl->getBody() );

        return $this->_createImageContent()->setType( $mimeType )->setName( $name )->setBase64EncodedData( $image );
    }

    /**
     * Header names are case-insensitive (Content-Type, Content-type, CONTENT-TYPE).
     */
    private function getContentType( array $headers ): string
    {
        foreach ( $headers as $name => $value ) {
            if ( 'content-type' === strtolower( str_replace( '_', '-', (string) $name ) ) ) {
                $value = is_array( $value ) ? (string) end( $value ) : (string) $value;
                return strtolower( trim( explode( ';', $value )[0] ) );
            }
        }
        return '';
    }

    /**
     * @param $path
     *
     * @return ImageContentInterface|null
     */
    public function fetchImageContentFromPath( $path ): ?ImageContentInterface
    {
        if ( ! $this->syncengineData->isMediaGalleryApiPassPathEnabled() ) {
            return null;
        }

        // Only files inside the configured import directory (symlinks and ../ resolved).
        $base     = realpath( $this->syncengineData->getMediaGalleryApiBasePath() );
        $relative = ltrim( (string) $path, '/' );

        // Checked on the given path first, so nothing outside the directory is looked up.
        if ( ! $base ) {
            throw new InputException( __( 'SyncEngine: Import directory does not exist' ) );
        }
        if ( $this->escapesDirectory( $relative ) ) {
            throw new InputException( __( 'SyncEngine: File is outside the import directory: ' . $path ) );
        }

        $file = realpath( $base . '/' . $relative );
        if ( ! $file || ! is_file( $file ) ) {
            throw new InputException( __( 'SyncEngine: File does not exist: ' . $path ) );
        }
        if ( ! str_starts_with( $file, $base . DIRECTORY_SEPARATOR ) ) {
            // A symlink inside the import directory that points elsewhere.
            throw new InputException( __( 'SyncEngine: File is outside the import directory: ' . $path ) );
        }

        $mimeType = (string) mime_content_type( $file );
        if ( ! str_starts_with( $mimeType, 'image/' ) ) {
            throw new InputException( __( 'SyncEngine: File not an image: ' . $path ) );
        }

        $name  = $this->parseFilename( $file );
        $image = base64_encode( (string) file_get_contents( $file ) );

        if ( empty( $image ) ) {
            throw new InputException( __( 'SyncEngine: Could not parse file: ' . $path ) );
        }

        return $this->_createImageContent()->setType( $mimeType )->setName( $name )->setBase64EncodedData( $image );
    }

    /**
     * True when the relative path climbs above its starting directory with "..".
     */
    private function escapesDirectory( string $relative ): bool
    {
        $depth = 0;
        foreach ( preg_split( '#[/\\\\]+#', $relative ) as $segment ) {
            if ( '..' === $segment ) {
                $depth--;
            } elseif ( '' !== $segment && '.' !== $segment ) {
                $depth++;
            }
            if ( $depth < 0 ) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param $path
     *
     * @return ImageContentInterface|null
     */
    public function fetchImageContent( $path_or_url ): ?ImageContentInterface
    {
        try {
            if ( ! pathinfo( $path_or_url, PATHINFO_EXTENSION ) ) {
                return null;
            }
        } catch ( \Exception $e ) {
            return null;
        }

        if ( ! str_starts_with( $path_or_url, 'http' ) ) {
            return $this->fetchImageContentFromPath( $path_or_url );
        }

        return $this->fetchImageContentFromUrl( $path_or_url );
    }

    /**
     * Size and SHA-256 hash of base64 image data, or null when the data is not valid base64.
     *
     * @return array{size: int, hash: string}|null
     */
    public function getImageDataFingerprint( string $base64image ): ?array
    {
        $raw = base64_decode( $base64image, true );
        if ( false === $raw || '' === $raw ) {
            return null;
        }

        return [ 'size' => strlen( $raw ), 'hash' => hash( 'sha256', $raw ) ];
    }

    /**
     * Fingerprint of an existing gallery entry. For a file on disk only its size is read here,
     * the file is hashed by imageFingerprintsMatch() when the sizes are equal.
     * Returns null when the image cannot be loaded (e.g. file missing on disk): it never matches.
     *
     * @param ProductAttributeMediaGalleryEntryInterface $entry
     *
     * @return array{size: int, hash: ?string, path?: string}|null
     */
    public function fetchProductImageFingerprint( $entry ): ?array
    {
        $existingEntryContent = $entry->getContent();

        if ( $existingEntryContent instanceof ImageContentInterface && $existingEntryContent->getBase64EncodedData() ) {
            return $this->getImageDataFingerprint( (string) $existingEntryContent->getBase64EncodedData() );
        }

        if ( ! $entry->getFile() ) {
            return null;
        }

        $path = $this->_getProductMediaPath( $entry->getFile() );
        $size = is_file( $path ) && is_readable( $path ) ? @filesize( $path ) : false;

        if ( ! $size ) {
            return null;
        }

        return [ 'size' => $size, 'hash' => null, 'path' => $path ];
    }

    /**
     * Compares sizes first and only hashes the existing file when they are equal (the hash is kept in $existing).
     *
     * @param array{size: int, hash: string}                 $input
     * @param array{size: int, hash: ?string, path?: string} $existing
     */
    public function imageFingerprintsMatch( array $input, array &$existing ): bool
    {
        if ( $input['size'] !== $existing['size'] ) {
            return false;
        }

        if ( null === $existing['hash'] ) {
            $existing['hash'] = (string) @hash_file( 'sha256', $existing['path'] ?? '' );
        }

        return '' !== $existing['hash'] && hash_equals( $existing['hash'], $input['hash'] );
    }

    public function aroundProcessMediaGallery(
        MediaGalleryProcessor $subject,
        \Closure $proceed,
        ProductInterface $product,
        $mediaGalleryEntries
    ) {
        if ( $this->syncengineData?->isMediaGalleryApiEnabled() ) {
            foreach ($mediaGalleryEntries as $k => $entry) {
                $base64image = $entry['content']['data'][ImageContentInterface::BASE64_ENCODED_DATA] ?? null;

                if ( '' !== $base64image || empty( $entry['file'] ) ) {
                    continue;
                }

                $imageContent = $this->fetchImageContent( $entry['file'] );

                if ( $imageContent instanceof ImageContentInterface ) {
                    $entry['content']['data'] = [
                        ImageContentInterface::BASE64_ENCODED_DATA => $imageContent->getBase64EncodedData(),
                        ImageContentInterface::TYPE => $imageContent->getType(),
                        ImageContentInterface::NAME => $imageContent->getName(),
                    ];
                } else {
                    unset( $entry['content'] );
                }

                $mediaGalleryEntries[$k] = $entry;
            }
        }

        $debug = [];

        if ( $this->syncengineData->isMediaGalleryApiSkipUnchangedEnabled() ) {

            $existingMediaGallery = $product->getMediaGalleryEntries();

            if ( ! empty( $existingMediaGallery ) ) {

                $updatesById = [];
                $existingById = [];
                $existingFingerprints = [];

                foreach ( $mediaGalleryEntries as $inputIndex => $mediaGalleryEntry ) {
                    if ( isset( $mediaGalleryEntry[ 'value_id' ] ) ) {
                        $updatesById[ $mediaGalleryEntry[ 'value_id' ] ] = $inputIndex;
                    }
                }

                foreach ( $existingMediaGallery as $existingMediaGalleryItem ) {
                    $existingById[ $existingMediaGalleryItem->getId() ] = $existingMediaGalleryItem;
                }

                $imageContentExists = function( $content, $id = null ) use ( &$existingById, &$existingFingerprints ) {
                    $input = $this->getImageDataFingerprint( (string) $content );
                    if ( null === $input ) {
                        return false;
                    }

                    foreach ( $id ? [ $id ] : array_keys( $existingById ) as $existingId ) {
                        if ( empty( $existingById[ $existingId ] ) ) {
                            continue;
                        }
                        if ( ! array_key_exists( $existingId, $existingFingerprints ) ) {
                            $existingFingerprints[ $existingId ] = $this->fetchProductImageFingerprint( $existingById[ $existingId ] );
                        }
                        if ( null !== $existingFingerprints[ $existingId ] && $this->imageFingerprintsMatch( $input, $existingFingerprints[ $existingId ] ) ) {
                            return $existingId;
                        }
                    }
                    return false;
                };

                foreach ( $mediaGalleryEntries as $k => $entry ) {
                    $id = $entry['value_id'] ?? null;

                    if ( empty( $entry['content'] ) ) {
                        continue;
                    }

                    if ( $id && empty( $existingById[ $id ] ) ) {
                        $debug[] = 'Non-existing Image Entry Id: ' . $id;
                    }

                    $base64image = $entry['content']['data'][ImageContentInterface::BASE64_ENCODED_DATA] ?? null;

                    if ( empty( $base64image ) ) {
                        continue;
                    }

                    $exists = $imageContentExists( $base64image, $id );

                    if ( $exists ) {

                        if ( isset( $updatesById[ $exists ] ) && $k !== $updatesById[ $exists ] ) {
                            // Duplicate entry.
                            unset( $mediaGalleryEntries[ $k ] );
                            $debug[] = 'Duplicate Existing image: ' . $exists;
                        } else {

                            unset( $entry['content'] ); // Remove base64 content.
                            $entry['file'] = $existingById[ $exists ]->getFile();
                            $entry['value_id'] = $exists;
                            // @todo Keep existing types.
                            /*if ( empty( $entry['types'] ) ) {
                                $entry['types'] = $existingById[ $exists ]->getTypes();
                            }*/
                            $mediaGalleryEntries[ $k ] = $entry;

                            $debug[] = 'Existing Image: ' . $exists;
                        }

                    } else {

                        // Non-existing images cannot have a value ID.
                        unset( $entry['value_id'] );
                        $mediaGalleryEntries[ $k ] = $entry;

                        $debug[] = 'Override: ' . ( $id ?? $exists ?? '' ) . ' | ' . ( $entry['file'] ?? '' );
                    }
                }

                $debug[] = 'Total existing content: ' . count( $existingFingerprints );

            } else {
                $debug[] = 'Empty existing: ';
            }
        }
        //throw new InputException( __( json_encode( $mediaGalleryEntries ) ) );

        $returnValue = $proceed($product, $mediaGalleryEntries);
        return $returnValue;
    }

}
