<?php
declare(strict_types=1);

namespace JCIT\jobqueue\tests\unit\actions;

use Codeception\Test\Unit;
use JCIT\jobqueue\actions\DaemonAction;
use JCIT\jobqueue\exceptions\PermanentException;
use JCIT\jobqueue\exceptions\RetryException;
use JCIT\jobqueue\factories\JobFactory;
use JCIT\jobqueue\jobs\HelloJob;
use League\Tactician\CommandBus;
use League\Tactician\Middleware;
use Pheanstalk\Contract\JobIdInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;
use Pheanstalk\Exception\JobNotFoundException;
use Pheanstalk\Values\Job;
use Pheanstalk\Values\JobId;
use Pheanstalk\Values\JobState;
use Pheanstalk\Values\JobStats;
use Pheanstalk\Values\TubeName;
use PHPUnit\Framework\MockObject\MockObject;
use yii\base\BaseObject;
use yii\base\InvalidConfigException;
use yii\base\Module;
use yii\console\Application;
use yii\console\Controller;
use yii\db\Connection;

class DaemonActionTest extends Unit
{
    private \ArrayObject $log;

    protected function _before(): void
    {
        parent::_before();
        if (!class_exists(\Yii::class, false)) {
            require_once dirname((new \ReflectionClass(BaseObject::class))->getFileName(), 2) . '/Yii.php';
        }
        $this->log = new \ArrayObject();
    }

    protected function _after(): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_sigprocmask(SIG_UNBLOCK, [SIGTERM, SIGINT]);
        }
        parent::_after();
    }

    private function createBeanstalk(int $releases = 0, ?\Throwable $touchException = null): BeanstalkInterface&MockObject
    {
        $jobId = new JobId('1');
        $job = new Job($jobId, (new JobFactory())->saveToJson(new HelloJob('world')));
        $stats = new JobStats($jobId, new TubeName('default'), JobState::RESERVED, 512, 0, 0, 60, 60, 0, 1, 0, $releases, 0, 0);

        $beanstalk = $this->createMock(BeanstalkInterface::class);
        $reserved = false;
        $beanstalk->method('reserveWithTimeout')->willReturnCallback(function () use (&$reserved, $job) {
            if ($reserved) {
                throw new \LogicException('No more jobs');
            }
            $reserved = true;
            return $job;
        });
        $beanstalk->method('statsJob')->willReturn($stats);
        $beanstalk->method('bury')->willReturnCallback(fn () => $this->log->append('buried'));
        $beanstalk->method('release')->willReturnCallback(
            fn (JobIdInterface $job, int $priority, int $delay) => $this->log->append("released {$priority} {$delay}")
        );
        $beanstalk->method('touch')->willReturnCallback(function () use ($touchException) {
            $this->log->append('touched');
            if ($touchException) {
                throw $touchException;
            }
        });

        return $beanstalk;
    }

    /**
     * Runs until there are no more jobs, or until the callback of a signal throws.
     */
    private function runAction(PheanstalkSubscriberInterface $beanstalk, \Closure $handler, array $config = []): void
    {
        $commandBus = new CommandBus([
            new class ($handler) implements Middleware {
                public function __construct(private readonly \Closure $handler)
                {
                }

                public function execute($command, callable $next)
                {
                    ($this->handler)();
                }
            }
        ]);
        $controller = new class ('job-queue', new Application(['id' => 'test', 'basePath' => __DIR__])) extends Controller {
            public function stdout($string): int
            {
                return 0;
            }
        };
        $action = new DaemonAction('daemon', $controller, $beanstalk, $commandBus, new Connection(), new JobFactory(), $config);

        try {
            $action->run(0);
        } catch (\LogicException $e) {
            $this->log->append($e->getMessage());
        }
    }

    public function testBuryOnException(): void
    {
        $this->runAction($this->createBeanstalk(), fn () => throw new \RuntimeException('Failed'));
        $this->assertSame(['buried', 'No more jobs'], $this->log->getArrayCopy());
    }

    public function testDeleteOnPermanentException(): void
    {
        $beanstalk = $this->createBeanstalk();
        $beanstalk->expects($this->once())->method('delete');
        $this->runAction($beanstalk, fn () => throw new PermanentException('Failed'));
        $this->assertSame(['No more jobs'], $this->log->getArrayCopy());
    }

    public function testRetry(): void
    {
        $this->runAction($this->createBeanstalk(1), fn () => throw new RetryException('Failed', 30, 3));
        $this->assertSame(['released 512 30', 'No more jobs'], $this->log->getArrayCopy());
    }

    public function testRetryMaxAttempts(): void
    {
        $this->runAction($this->createBeanstalk(2), fn () => throw new RetryException('Failed', 30, 3));
        $this->assertSame(['buried', 'No more jobs'], $this->log->getArrayCopy());
    }

    public function testContinuesWhenJobIsLost(): void
    {
        $beanstalk = $this->createBeanstalk();
        $beanstalk->expects($this->once())->method('delete')->willThrowException(new JobNotFoundException());
        $this->runAction($beanstalk, fn () => null);
        $this->assertSame(['No more jobs'], $this->log->getArrayCopy());
    }

    public function testTouchesLongJob(): void
    {
        if (!function_exists('pcntl_alarm')) {
            $this->markTestSkipped('The pcntl extension is required.');
        }

        $this->runAction($this->createBeanstalk(), function () {
            $end = microtime(true) + 1.5;
            while (microtime(true) < $end) {
                usleep(10000);
            }
        }, ['touchInterval' => 1]);
        $this->assertSame(['touched', 'No more jobs'], $this->log->getArrayCopy());
    }

    public function testFinishesJobBeforeStopping(): void
    {
        if (!function_exists('pcntl_signal')) {
            $this->markTestSkipped('The pcntl extension is required.');
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => throw new \LogicException('Stopped'));

        $beanstalk = $this->createBeanstalk();
        $beanstalk->expects($this->once())
            ->method('delete')
            ->willReturnCallback(fn () => $this->log->append('deleted'));

        $this->runAction($beanstalk, function () {
            posix_kill(posix_getpid(), SIGTERM);
            $this->log->append('handled');
        });
        $this->assertSame(['handled', 'deleted', 'Stopped'], $this->log->getArrayCopy());
    }

    public function testContinuesJobWhenTouchFails(): void
    {
        if (!function_exists('pcntl_alarm')) {
            $this->markTestSkipped('The pcntl extension is required.');
        }

        $beanstalk = $this->createBeanstalk(touchException: new \RuntimeException('Connection lost'));
        $beanstalk->expects($this->once())
            ->method('delete')
            ->willReturnCallback(fn () => $this->log->append('deleted'));

        $this->runAction($beanstalk, function () {
            posix_kill(posix_getpid(), SIGALRM);
            $this->log->append('handled');
        });
        $this->assertSame(['touched', 'handled', 'deleted', 'No more jobs'], $this->log->getArrayCopy());
    }

    public function testDoesNotTouchFinishedJob(): void
    {
        if (!function_exists('pcntl_alarm')) {
            $this->markTestSkipped('The pcntl extension is required.');
        }

        $beanstalk = $this->createBeanstalk();
        $beanstalk->expects($this->once())
            ->method('delete')
            ->willReturnCallback(function () {
                posix_kill(posix_getpid(), SIGALRM);
                $this->log->append('deleted');
            });

        $this->runAction($beanstalk, fn () => null);
        $this->assertSame(['deleted', 'No more jobs'], $this->log->getArrayCopy());
    }

    public function testTouchingCanBeDisabled(): void
    {
        if (!function_exists('pcntl_alarm')) {
            $this->markTestSkipped('The pcntl extension is required.');
        }

        // Returns the seconds that were left on the alarm
        $this->runAction($this->createBeanstalk(), fn () => $this->log->append(pcntl_alarm(0)), ['touchInterval' => 0]);
        $this->assertSame([0, 'No more jobs'], $this->log->getArrayCopy());
    }

    public function testRequiresConsoleApplication(): void
    {
        new Application(['id' => 'test', 'basePath' => __DIR__]);
        $controller = new Controller('job-queue', new Module('test'));

        $this->expectException(InvalidConfigException::class);
        new DaemonAction('daemon', $controller, $this->createBeanstalk(), new CommandBus([]), new Connection(), new JobFactory());
    }
}
