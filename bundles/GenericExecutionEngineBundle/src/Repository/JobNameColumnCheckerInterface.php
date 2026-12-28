<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\GenericExecutionEngineBundle\Repository;

use Doctrine\DBAL\Exception;

/**
 * Tells whether the job run table already has the job name column. The column is added by an
 * upgrade step, so code using it must cope with installations that have not run it yet.
 *
 * @internal
 */
interface JobNameColumnCheckerInterface
{
    /**
     * @throws Exception
     */
    public function exists(): bool;
}
