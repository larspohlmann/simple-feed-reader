<?php

declare(strict_types=1);

namespace App\Tests\PhpStan;

/** An event listener's name ends in Listener. */
final readonly class ListenerNames implements ServiceRoleChecker
{
    public function violationsIn(ServiceRoleMap $map): array
    {
        $violations = [];
        foreach ($map->classes() as $class) {
            $violation = self::listenerViolation($class);
            if (null !== $violation) {
                $violations[] = $violation;
            }
        }

        return $violations;
    }

    private static function listenerViolation(ServiceRoleClass $class): ?ServiceRoleViolation
    {
        if (
            !$class->isPlainClass() || !EventListenerDeclarations::isEventListener($class->reflection)
            || str_ends_with($class->shortName(), 'Listener')
        ) {
            return null;
        }

        return new ServiceRoleViolation(
            ServiceRoleCheck::ListenerName,
            $class,
            'is an event listener, so its name ends in Listener',
            $class->name() . 'Listener',
        );
    }
}
