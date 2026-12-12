<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Blocks\Node;

/**
 * Modulo senza pezzi (ADR-017): aggiunge in coda i figli generati, uno nc/form-step per passo con i suoi campi
 * e poi un nc/form-actions. Un modulo che ha già pezzi tra i discendenti resta com'è.
 */
final class FormPresetExpander
{
    public static function expand(Node $form): Node
    {
        if (self::hasPieces($form)) {
            return $form;
        }

        $config = FormConfig::fromNode($form->id, $form->settings, $form->content);
        $count = max(1, count($config->steps));
        $groups = array_fill(0, $count, []);
        foreach ($config->fields as $field) {
            if ($field['type'] === 'context') {
                continue;
            }
            $groups[min($field['step'], $count - 1)][] = $field['name'];
        }

        $n = 0;
        $pieces = [];
        foreach ($groups as $index => $names) {
            $stepId = self::id($form, $n++);
            $fields = [];
            foreach ($names as $name) {
                $fields[] = new Node(
                    id: self::id($form, $n++),
                    type: FormPieces::FIELD,
                    settings: ['name' => $name],
                );
            }
            $pieces[] = new Node(
                id: $stepId,
                type: FormPieces::STEP,
                settings: ['step' => $index],
                children: $fields,
            );
        }
        $pieces[] = new Node(id: self::id($form, $n), type: FormPieces::ACTIONS);

        return new Node(
            id: $form->id,
            type: $form->type,
            content: $form->content,
            settings: $form->settings,
            style: $form->style,
            visibility: $form->visibility,
            bind: $form->bind,
            children: [...$form->children, ...$pieces],
            ref: $form->ref,
            behaviors: $form->behaviors,
        );
    }

    private static function hasPieces(Node $node): bool
    {
        foreach ($node->children as $child) {
            if (in_array($child->type, FormPieces::TYPES, true) || self::hasPieces($child)) {
                return true;
            }
        }

        return false;
    }

    /** Id generato: non è mai valido in un documento, perché inizia con "_". */
    private static function id(Node $form, int $n): string
    {
        return '_' . $form->id . '_' . $n;
    }
}
