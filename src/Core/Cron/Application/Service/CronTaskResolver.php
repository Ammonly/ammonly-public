<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use DomainException;
use Psr\Container\ContainerInterface;
use ReflectionClass;

/**
 * Resolves validated cron/queue task instances for `bin/cron`, `cron:run`, and `queue:run`.
 *
 * Resolution order (fail-close):
 * 1. Reject classes outside the `App\` namespace, missing classes, and non-`CronTaskInterface` classes.
 * 2. Tasks explicitly registered in the DI container (module or extension `Config/di.php`) are built by the
 *    container, so constructor dependencies are injected.
 * 3. Unregistered tasks are instantiated only when every constructor parameter is optional (legacy built-in
 *    task contract); unregistered tasks with required dependencies fail loudly with an actionable message.
 */
final readonly class CronTaskResolver
{
    private const string ALLOWED_TASK_NAMESPACE_REGEX = '/^(?:\\\\)?App(?:\\\\[A-Za-z_]\w*)+$/';

    public function __construct(private ?ContainerInterface $container = null)
    {
    }

    public function resolve(string $commandClass): CronTaskInterface
    {
        $cleanClass = $this->assertValidTaskClass($commandClass);

        if ($this->container !== null && $this->container->has($cleanClass)) {
            $resolved = $this->container->get($cleanClass);
            if (!$resolved instanceof CronTaskInterface) {
                throw new DomainException(sprintf(
                    'DI container returned "%s" for task "%s" instead of a CronTaskInterface instance.',
                    get_debug_type($resolved),
                    $cleanClass
                ));
            }

            return $resolved;
        }

        $constructor = (new ReflectionClass($cleanClass))->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new DomainException(sprintf(
                'Task "%s" requires constructor dependencies but is not registered in the DI container; '
                . 'register it in the module or extension Config/di.php.',
                $cleanClass
            ));
        }

        return new $cleanClass();
    }

    /**
     * @return class-string<CronTaskInterface>
     */
    private function assertValidTaskClass(string $commandClass): string
    {
        $cleanClass = ltrim(trim($commandClass), '\\');
        if (preg_match(self::ALLOWED_TASK_NAMESPACE_REGEX, $cleanClass) !== 1) {
            throw new DomainException(sprintf(
                'Command class "%s" is outside the allowed App\\ namespace.',
                $cleanClass
            ));
        }
        if (!class_exists($cleanClass)) {
            throw new DomainException(sprintf('Command class "%s" not found.', $cleanClass));
        }
        if (!is_subclass_of($cleanClass, CronTaskInterface::class)) {
            throw new DomainException(sprintf(
                'Command class "%s" does not implement CronTaskInterface.',
                $cleanClass
            ));
        }

        return $cleanClass;
    }
}
