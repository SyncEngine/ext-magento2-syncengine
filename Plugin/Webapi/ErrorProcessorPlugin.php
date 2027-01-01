<?php

namespace SyncEngine\Connector\Plugin\Webapi;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Webapi\Exception as WebapiException;

class ErrorProcessorPlugin
{
    public function __construct(
        private readonly UserContextInterface $userContext
    ) {
    }

    /**
     * @param  \Magento\Framework\Webapi\ErrorProcessor  $subject
     * @param  \Exception      $masked
     * @param  \Exception      $original
     *
     * @return \Exception|\Magento\Framework\Webapi\Exception
     */
    public function afterMaskException( $subject, $masked, $original ) {
        $maskedMessage = $masked->getMessage();

        if ( ! $masked instanceof WebapiException || ! $this->isTrustedCaller() ) {
            return $masked;
        }

        if ( $this->isGenericMessage( $maskedMessage ) && $masked->getHttpCode() >= 500 ) {
            $safeMessage = $this->sanitizeMessage( $original->getMessage() );

            // Insert safe message after "Internal Error." or "Server internal error."
            return new WebapiException(
                __( '%1 | SyncEngine debug: %2', $maskedMessage, $safeMessage ),
                $masked->getCode(),
                $masked->getHttpCode(),
                $masked->getDetails(),
                $masked->getName(),
                $masked->getErrors(),
                $masked->getStackTrace()
            );
        }

        return $masked;
    }

    /**
     * Only admin and integration tokens get the original message, never guests or customers.
     */
    private function isTrustedCaller(): bool
    {
        return in_array(
            (int) $this->userContext->getUserType(),
            [ UserContextInterface::USER_TYPE_ADMIN, UserContextInterface::USER_TYPE_INTEGRATION ],
            true
        );
    }

    private function isGenericMessage( string $message ): bool
    {
        $normalized = strtolower( $message );

        return (
            str_contains( $normalized, 'internal error' )
            || str_contains( $normalized, 'report id' )
            || str_contains( $normalized, 'see exception log for details' ) );
    }

    private function sanitizeMessage( string $message ): string
    {
        // Remove any absolute paths (Unix & Windows)
        // Example: /var/www/html/file.php or C:\xampp\htdocs\file.php
        $message = preg_replace( '#(/[^ ]+)+|[A-Z]:\\\\[^\s]+#i', '[path removed]', $message );
        return trim( $message );
    }
}
