# Job Queue for Yii2 (based on Beanstalkd)

[![Build status](https://github.com/JC-IT/yii2-job-queue/actions/workflows/ci.yaml/badge.svg?branch=master)](https://github.com/JC-IT/yii2-job-queue/actions/workflows/ci.yaml?query=branch%3Amaster)
[![Code coverage](https://img.shields.io/endpoint?url=https%3A%2F%2Fraw.githubusercontent.com%2FJC-IT%2Fyii2-job-queue%2Fbadges%2Fcoverage.json)](https://github.com/JC-IT/yii2-job-queue/actions/workflows/ci.yaml?query=branch%3Amaster)
[![Latest version](https://img.shields.io/packagist/v/jc-it/yii2-job-queue)](https://packagist.org/packages/jc-it/yii2-job-queue)
[![PHP version](https://img.shields.io/packagist/dependency-v/jc-it/yii2-job-queue/php)](https://packagist.org/packages/jc-it/yii2-job-queue)
[![License](https://img.shields.io/packagist/l/jc-it/yii2-job-queue)](LICENSE)

This extension provides a package that implements a queue, workers and jobs.

```bash
$ composer require jc-it/yii2-job-queue
```

or add

```
"jc-it/yii2-job-queue": "<latest version>"
```

to the `require` section of your `composer.json` file.

## Configuration

- You need to have Beanstalk installed (`sudo apt install beanstalkd`)
- Apply configuration:

```php
'container' => [
    'definitions' => [
        \League\Tactician\CommandBus::class => function(\yii\di\Container $container) {
            return new \League\Tactician\CommandBus([
                new \League\Tactician\Handler\CommandHandlerMiddleware (
                    $container->get(\League\Tactician\Handler\CommandNameExtractor\CommandNameExtractor::class),
                    $container->get(\League\Tactician\Handler\Locator\HandlerLocator::class),
                    $container->get(\League\Tactician\Handler\MethodNameInflector\MethodNameInflector::class)
                )
            ]);
        },
        \JCIT\jobqueue\components\ContainerMapLocator::class => function(\yii\di\Container $container) {
            $result = new \JCIT\jobqueue\components\ContainerMapLocator($container);
            // Register handlers here
            // i.e. $result->setHandlerForCommand(\JCIT\jobqueue\jobs\HelloJob::class, \JCIT\jobqueue\jobHandlers\HelloHandler::class);
            return $result;
        },
        \League\Tactician\Handler\CommandNameExtractor\CommandNameExtractor::class => \League\Tactician\Handler\CommandNameExtractor\ClassNameExtractor::class,
        \League\Tactician\Handler\Locator\HandlerLocator::class => \JCIT\jobqueue\components\ContainerMapLocator::class,
        \JCIT\jobqueue\interfaces\JobFactoryInterface::class => \JCIT\jobqueue\factories\JobFactory::class,
        \JCIT\jobqueue\interfaces\JobQueueInterface::class => \JCIT\jobqueue\components\jobQueues\Beanstalk::class,
        \League\Tactician\Handler\MethodNameInflector\MethodNameInflector::class => \League\Tactician\Handler\MethodNameInflector\HandleInflector::class,
        \Pheanstalk\Contract\PheanstalkSubscriberInterface::class => \Pheanstalk\Pheanstalk::class,
        \Pheanstalk\Contract\SocketFactoryInterface::class => function() {
            return new \Pheanstalk\SocketFactory('localhost', 11300);
        },
    ]
],
```

- Register Daemon action in controller:

```php
public function actions(): array
{
    return [
        'daemon' => \JCIT\jobqueue\actions\DaemonAction::class,
    ];
}
```
- Run action, i.e. `./yii job-queue/daemon`

### Optional: install daemon as service

Look [here](https://www.yiiframework.com/extension/yiisoft/yii2-queue/doc/guide/2.0/en/worker) to see an example how a console action can be installed as a linux service.

When the `pcntl` extension is installed, the daemon:
- Finishes its current job when it receives `SIGTERM` or `SIGINT`. Give the service enough time to do so, i.e. with `TimeoutStopSec` in systemd.
- Keeps its current job reserved, also when it takes longer than its `ttr`, by touching it every 20 seconds (`touchInterval` of the action). The `ttr` of a job must be higher than this interval.
  - PHP cannot do this during a single blocking call, i.e. `exec()` or a slow query. The `ttr` must also be higher than the longest one, otherwise another worker can start the same job.
  - It uses `SIGALRM`, so a `sleep()` in a handler can return early.

## Quick test

- Execute steps in Configuration
- Register `\JCIT\jobqueue\jobs\HelloJob::class` and `\JCIT\jobqueue\jobHandlers\HelloHandler::class` in the `ContainerMapLocator` (as shown in the configuration)
- Create `JobQueueController` console controller
```php
class JobQueueController extends \yii\console\Controller
{
    public $defaultAction = 'daemon';

    public function actionTest(
        \JCIT\jobqueue\interfaces\JobQueueInterface $jobQueue
    ) {
        $task = \Yii::createObject(\JCIT\jobqueue\jobs\HelloJob::class, ['world']);
        $jobQueue->putJob($task);
    }

    /**
     * @return array
     */
    public function actions(): array
    {
        return [
            'daemon' => [
                'class' => \JCIT\jobqueue\actions\DaemonAction::class,
            ]
        ];
    }
}
```
- Run in one console `src/yii job-queue`
- Run in a second console `src/yii job-queue/test`
- The console that runs the daemon will show `Hello world`
- **NOTE** the daemon must be restarted when handlers have changed

## Own implementations
- Create Job (that implements `\JCIT\jobqueue\interfaces\JobInterface::class`) which should not do more than carry data
- Create JobHandler (that implements `\JCIT\jobqueue\interfaces\JobHandlerInterface::class`) which handles the handling of the job
  - Injection should be done on construction of the handler

## Failed jobs
What happens with a job depends on what its handler throws:
- `\JCIT\jobqueue\exceptions\PermanentException`: the job is deleted
- `\JCIT\jobqueue\exceptions\RetryException`: the job is handled again after `delay` seconds, it is buried after `maxAttempts` attempts. Only use this when the handler can safely run again.
- Anything else: the job is buried

```php
throw new \JCIT\jobqueue\exceptions\RetryException('Mail server unavailable', delay: 60, maxAttempts: 5, previous: $e);
```

## Logging
To extend with an easy ActiveRecord logging of the jobs, look at https://packagist.org/packages/jc-it/yii2-job-queue-logging.

## Recurring jobs
To extend with easy ActiveRecord based recurring jobs, look at https://packagist.org/packages/jc-it/yii2-job-queue-recurring.

## Credits
- [Sam Mousa](https://github.com/SamMousa)
- [Joey Claessen](https://github.com/joester89)
