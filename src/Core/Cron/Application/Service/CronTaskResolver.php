<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use DomainException;
use PDO;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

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

    public function resolve(
        string $commandClass,
        ?PDO $fallbackPdo = null,
        ?string $tablePrefix = null,
    ): CronTaskInterface {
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

        $reflection = new ReflectionClass($cleanClass);
        $constructor = $reflection->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new DomainException(sprintf(
                'Task "%s" requires constructor dependencies but is not registered in the DI container; '
                . 'register it in the module or extension Config/di.php.',
                $cleanClass
            ));
        }
        if ($constructor === null || ($fallbackPdo === null && $tablePrefix === null)) {
            return new $cleanClass();
        }

        $namedArgs = $this->buildOptionalConstructorContext($constructor->getParameters(), $fallbackPdo, $tablePrefix);

        return $namedArgs !== [] ? $reflection->newInstanceArgs($namedArgs) : new $cleanClass();
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @return array<string, mixed>
     */
    private function buildOptionalConstructorContext(
        array $parameters,
        ?PDO $fallbackPdo,
        ?string $tablePrefix,
    ): array {
        $args = [];
        foreach ($parameters as $param) {
            $name = $param->getName();
            if ($fallbackPdo !== null && $this->parameterAcceptsType($param, PDO::class)) {
                $args[$name] = $fallbackPdo;
            } elseif (
                $tablePrefix !== null
                && in_array($name, ['tablePrefix', 'prefix'], true)
                && $this->parameterAcceptsType($param, 'string')
            ) {
                $args[$name] = $tablePrefix;
            }
        }

        return $args;
    }

    private function parameterAcceptsType(ReflectionParameter $param, string $expectedType): bool
    {
        $type = $param->getType();
        if ($type instanceof ReflectionNamedType) {
            return $type->getName() === $expectedType || $type->getName() === 'mixed';
        }
        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && $member->getName() === $expectedType) {
                    return true;
                }
            }
        }

        return false;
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
