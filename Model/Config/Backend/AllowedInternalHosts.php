<?php
/**
 * SyncEngine
 * Copyright (C) SyncEngine
 *
 * @license http://opensource.org/licenses/gpl-3.0.html GNU General Public License,version 3 (GPL-3.0)
 */

namespace SyncEngine\Connector\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\ValidatorException;
use SyncEngine\Connector\Model\ImageUrlGuard;

/**
 * Validates the "allowed internal hosts" list: every entry must be a host name, IP address or CIDR range.
 */
class AllowedInternalHosts extends Value
{
    public function beforeSave()
    {
        $entries = ImageUrlGuard::splitList( (string) $this->getValue() );

        foreach ( $entries as $entry ) {
            $error = ImageUrlGuard::validateEntry( $entry );
            if ( null !== $error ) {
                throw new ValidatorException( __( 'Allowed internal hosts: "%1" is %2.', $entry, $error ) );
            }
        }

        $this->setValue( implode( "\n", $entries ) );

        return parent::beforeSave();
    }
}
