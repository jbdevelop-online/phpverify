<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Type;

use PhpParser\Node\Name;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Exception\UnsupportedException;

/**
 * The classes of the analysed source whose objects can be modelled.
 */
interface ClassModelsInterface
{
    /**
     * Returns the model of a class.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return ClassModelData Class model.
     * @throws UnsupportedException When the source declares no such class or its contracts cannot be modelled.
     */
    public function model(string $key): ClassModelData;

    /**
     * Returns the models of the classes of the source that extend a class, directly or not.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return list<ClassModelData> Class models.
     * @throws UnsupportedException When the contracts of one cannot be modelled.
     */
    public function descendants(string $key): array;

    /**
     * Returns the type of references to objects of a named class.
     *
     * @param Name $name Name-resolved class name.
     * @return ObjectType Object type.
     * @throws UnsupportedException When the source does not declare the class once, may have subclasses that are not known, or uses unsupported features for its objects.
     */
    public function objectType(Name $name): ObjectType;
}
