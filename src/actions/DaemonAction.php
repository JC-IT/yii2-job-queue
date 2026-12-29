<?php
declare(strict_types=1);

namespace JCIT\jobqueue\actions;

use Closure;
use JCIT\jobqueue\events\JobQueueEvent;
use JCIT\jobqueue\exceptions\PermanentException;
use JCIT\jobqueue\exceptions\RetryException;
use JCIT\jobqueue\interfaces\JobFactoryInterface;
use League\Tactician\CommandBus;
use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;
use Pheanstalk\Exception\JobNotFoundException;
use Pheanstalk\Values\Job;
use yii\base\Action;
use yii\base\InvalidConfigException;
use yii\console\Application;
use yii\db\Connection;
use yii\helpers\Console;

class DaemonAction extends Action
{
    public int $reserveWithTimeout = 120;

    /**
     * Seconds between telling beanstalk that the current job is still running, must be lower than the ttr of the jobs.
     * PHP cannot do this during a single blocking call, so the ttr must also be higher than the longest one of those.
     * Requires the pcntl extension, 0 to disable.
     */
    public int $touchInterval = 20;

    private ?Job $currentJob = null;

    public function __construct(
        $id,
        $controller,
        private readonly PheanstalkSubscriberInterface $beanstalk,
        private readonly CommandBus $commandBus,
        private readonly Connection $db,
        private readonly JobFactoryInterface $jobFactory,
        $config = []
    ) {
        parent::__construct($id, $controller, $config);
    }

    private function bury(Job $job, \Throwable $t): void
    {
        \Yii::error($t, self::class);
        $this->controller->stdout(PHP_EOL . "Burying job({$job->getId()}) with message: {$t->getMessage()}" . PHP_EOL, Console::FG_YELLOW);
        $this->settle($job, fn () => $this->beanstalk->bury($job));
    }

    private function handleJob(Job $job): void
    {
        $this->startTouching($job);

        try {
            $jobCommand = $this->jobFactory->createFromJson($job->getData());
            $event = new JobQueueEvent($jobCommand);
            \Yii::$app->trigger($event::EVENT_JOB_QUEUE_HANDLE, $event);

            $jobClass = get_class($jobCommand);
            $this->controller->stdout(PHP_EOL . "Starting job: {$jobClass}({$job->getId()})" . PHP_EOL, Console::FG_CYAN);
            $this->commandBus->handle($jobCommand);
        } catch (PermanentException $e) {
            \Yii::error($e, self::class);
            $this->controller->stdout(PHP_EOL . "Deleting job({$job->getId()}) with permanent exception: {$e->getMessage()}" . PHP_EOL, Console::FG_RED);
            $this->settle($job, fn () => $this->beanstalk->delete($job));
            return;
        } catch (RetryException $e) {
            $this->retry($job, $e);
            return;
        } catch (\Throwable $t) {
            $this->bury($job, $t);
            return;
        }

        $this->controller->stdout("Deleting job: {$job->getId()}" . PHP_EOL, Console::FG_GREEN);
        $this->settle($job, fn () => $this->beanstalk->delete($job));
    }

    /**
     * Hold back stop requests, they are handled as soon as they are no longer held. Without pcntl a job can be interrupted.
     */
    private function holdSignals(bool $hold): void
    {
        if (function_exists('pcntl_sigprocmask')) {
            pcntl_sigprocmask($hold ? SIG_BLOCK : SIG_UNBLOCK, [SIGTERM, SIGINT]);
        }
    }

    public function init(): void
    {
        if (!$this->controller->module instanceof Application) {
            throw new InvalidConfigException('This action can only be used in a console application.');
        }

        parent::init();
    }

    private function retry(Job $job, RetryException $e): void
    {
        $this->settle($job, function () use ($job, $e) {
            $stats = $this->beanstalk instanceof PheanstalkManagerInterface ? $this->beanstalk->statsJob($job) : null;

            // Without the stats the attempts cannot be counted, so the job could be retried forever
            if (is_null($stats) || $stats->releases + 1 >= $e->getMaxAttempts()) {
                $this->bury($job, $e);
                return;
            }

            \Yii::warning($e, self::class);
            $this->controller->stdout(PHP_EOL . "Retrying job({$job->getId()}) in {$e->getDelay()} seconds with message: {$e->getMessage()}" . PHP_EOL, Console::FG_YELLOW);
            $this->beanstalk->release($job, $stats->priority, $e->getDelay());
        });
    }

    public function run(
        $reserveWithTimeout = null
    ): void {
        $reserveWithTimeout = $reserveWithTimeout ?? $this->reserveWithTimeout;

        $this->controller->stdout("Waiting for jobs" . PHP_EOL, Console::FG_CYAN);

        while (true) {
            $this->controller->stdout('.', Console::FG_CYAN);
            // Only stop while waiting for a job, a job that has been reserved is finished first
            $this->holdSignals(false);
            $job = $this->beanstalk->reserveWithTimeout($reserveWithTimeout);
            $this->holdSignals(true);
            if (isset($job)) {
                $this->handleJob($job);
            }

            $this->db->close();

            \Yii::getLogger()->flush(true);
        }
    }

    /**
     * When a job ran longer than its ttr, beanstalk may have given it to another worker. That must not stop this worker.
     */
    private function settle(Job $job, Closure $callback): void
    {
        $this->stopTouching();

        try {
            $callback();
        } catch (JobNotFoundException $e) {
            \Yii::warning("Job({$job->getId()}) is no longer reserved by this worker, it probably took longer than its ttr.", self::class);
        }
    }

    private function startTouching(Job $job): void
    {
        if ($this->touchInterval <= 0 || !function_exists('pcntl_alarm')) {
            return;
        }

        $this->currentJob = $job;
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function () {
            if (is_null($this->currentJob)) {
                return;
            }

            try {
                $this->beanstalk->touch($this->currentJob);
                pcntl_alarm($this->touchInterval);
            } catch (\Throwable $t) {
                // Must not end up in the handler of the job
                \Yii::warning($t, self::class);
            }
        });
        pcntl_alarm($this->touchInterval);
    }

    private function stopTouching(): void
    {
        if (!is_null($this->currentJob)) {
            pcntl_alarm(0);
            $this->currentJob = null;
        }
    }
}
