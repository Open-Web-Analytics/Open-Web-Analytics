<?php

/**
 * A partition command's method by name, for a test to invoke: the command's
 * own, or else its table upkeep's (Classes\PartitionUpkeep, reached through
 * the command's upkeep(), so the command's seams for today and the database
 * still apply).
 */
final class PartitionMethod
{
    public function __construct(private object|string $target, private string $name)
    {
    }

    /** @return mixed */
    public function invoke(?object $object = null, mixed ...$args)
    {
        return $this->invokeArgs($object, $args);
    }

    /** @return mixed */
    public function invokeArgs(?object $object = null, array $args = [])
    {
        $object = $object ?? $this->target;

        if (method_exists($object, $this->name)) {
            return (new ReflectionMethod($object, $this->name))->invokeArgs($object, $args);
        }

        $upkeep = (new ReflectionMethod($object, 'upkeep'))->invoke($object);

        return $upkeep->{$this->name}(...$args);
    }
}
