<?php
declare(strict_types=1);

namespace JCIT\jobqueue\tests\unit\components\jobQueues;

use Codeception\Test\Unit;
use JCIT\jobqueue\components\jobQueues\Beanstalk;
use JCIT\jobqueue\factories\JobFactory;
use JCIT\jobqueue\interfaces\JobInterface;
use JCIT\jobqueue\jobs\HelloJob;
use Pheanstalk\Connection;
use Pheanstalk\Contract\SocketFactoryInterface;
use Pheanstalk\Contract\SocketInterface;
use Pheanstalk\Pheanstalk;

class BeanstalkTest extends Unit
{
    public function testPut(): void
    {
        $written = '';
        $socket = $this->createMock(SocketInterface::class);
        $socket->method('write')->willReturnCallback(function (string $data) use (&$written) {
            $written .= $data;
        });
        $socket->method('getLine')->willReturn('INSERTED 1');
        $socketFactory = $this->createMock(SocketFactoryInterface::class);
        $socketFactory->method('create')->willReturn($socket);

        $counter = 0;
        $beforePut = static function (JobInterface $job) use (&$counter) {
            $counter++;
        };

        $jobFactory = new JobFactory();
        $job = new HelloJob('Test');
        $jobQueue = new Beanstalk(new Pheanstalk(new Connection($socketFactory)), $jobFactory, $beforePut);
        $jobQueue->putJob($job, 10, 20, 30);

        $data = $jobFactory->saveToJson($job);
        $this->assertSame('put 10 20 30 ' . strlen($data) . "\r\n{$data}\r\n", $written);
        $this->assertSame(1, $counter);
    }
}
