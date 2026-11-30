<?php

declare(strict_types=1);

namespace App\Module\Workflow\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** Supplies one kind of facts about a document to the engine. The module that owns the data implements it. */
#[AutoconfigureTag(self::TAG)]
interface DocumentFactProvider
{
    public const string TAG = 'app.workflow_document_fact_provider';

    /** @return class-string the class of the object that build() returns */
    public function factsClass(): string;

    /** False when the module that owns the facts is off on this instance. */
    public function isOn(): bool;

    /** The facts of one document, an instance of factsClass(). A provider only reads. */
    public function build(DocumentSnapshot $document): object;

    /** The translation key of the label of the module that owns the facts. */
    public function source(): string;
}
