<?php
declare(strict_types=1);

namespace JCIT\jobqueue\tests\unit\actions;

use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;

/**
 * Pheanstalk implements both, but it is final so it cannot be mocked
 */
interface BeanstalkInterface extends PheanstalkManagerInterface, PheanstalkSubscriberInterface
{
}
