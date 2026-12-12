<?php

declare(strict_types=1);

namespace Nucleo\Forms;

defined('ABSPATH') || exit;

use Nucleo\Schema\ValidationError;

/**
 * Controlli di composizione del modulo (ADR-017): ogni nc/form-field, nc/form-step e nc/form-actions al suo posto,
 * ogni campo in un solo nc/form-field, ogni passo in un solo nc/form-step. Chiamato da NativeFormRenderer::validateNode
 * sul nodo grezzo del modulo.
 */
final class FormPiecesValidator
{
    private const FORM = 'nc/native-form';
    private const PARTS = ['nc/form-part', 'nc/form-success'];

    /**
     * @param array<string,mixed> $node nodo nc/native-form grezzo
     * @return list<ValidationError>
     */
    public static function errors(array $node, string $path): array
    {
        $found = [];
        self::collect(is_array($node['children'] ?? null) ? $node['children'] : [], $path, [], [], $found);
        if (!array_filter($found, static fn (array $d): bool => in_array($d['type'], FormPieces::TYPES, true))) {
            return [];
        }

        $settings = self::settings($node);
        $count = is_array($settings['steps'] ?? null) ? count($settings['steps']) : 0;
        /** nome campo => tipo, dei campi dichiarati */
        $declared = [];
        /** nome campo => passo, dei campi dichiarati */
        $fieldSteps = [];
        foreach (is_array($settings['fields'] ?? null) ? $settings['fields'] : [] as $field) {
            if (!is_array($field) || !is_string($field['name'] ?? null) || isset($declared[$field['name']])) {
                continue;
            }
            $declared[$field['name']] = is_string($field['type'] ?? null) ? $field['type'] : '';
            $fieldSteps[$field['name']] = is_int($field['step'] ?? null) ? $field['step'] : 0;
        }
        $hasStep = array_filter($found, static fn (array $d): bool => $d['type'] === FormPieces::STEP) !== [];

        $errors = [];
        /** nome campo => numero di nc/form-field che lo mostrano */
        $placed = [];
        /** indice passo => numero di nc/form-step che lo mostrano */
        $stepsPlaced = [];
        $actions = 0;
        foreach ($found as $d) {
            $type = $d['type'];
            $child = $d['node'];
            $at = $d['path'];
            $isPiece = in_array($type, FormPieces::TYPES, true);

            if ($type === self::FORM) {
                $errors[] = self::error(
                    $at,
                    __('nc/native-form nested in a form', 'nucleo'),
                    null,
                    __('remove the nested form: its fields belong to the outer form', 'nucleo'),
                    'form_nested'
                );
            }
            if ($isPiece && array_intersect($d['types'], self::PARTS) !== []) {
                $errors[] = self::error(
                    $at,
                    __('form piece inside nc/form-part or nc/form-success', 'nucleo'),
                    $type,
                    __('place the form pieces directly in nc/native-form, not in its parts', 'nucleo'),
                    'piece_in_part'
                );
            }
            if ($isPiece && (!empty($child['visibility'] ?? null) || !empty($child['bind'] ?? null))) {
                $errors[] = self::error(
                    $at,
                    __('form piece with visibility or bind', 'nucleo'),
                    $type,
                    __('remove visibility and bind from the form piece', 'nucleo'),
                    'piece_visibility'
                );
            }

            if ($type === FormPieces::FIELD) {
                $name = self::settings($child)['name'] ?? null;
                if (!is_string($name) || !isset($declared[$name])) {
                    $errors[] = self::error(
                        $at,
                        __('form-field names a field not declared in settings.fields', 'nucleo'),
                        $name,
                        __('use the name of a field of settings.fields', 'nucleo'),
                        'piece_unknown_field'
                    );
                } elseif ($declared[$name] === 'context') {
                    $errors[] = self::error(
                        $at,
                        __('form-field names a context field', 'nucleo'),
                        $name,
                        __('context fields are not shown: remove the nc/form-field', 'nucleo'),
                        'piece_context_field'
                    );
                } else {
                    $placed[$name] = ($placed[$name] ?? 0) + 1;
                    if ($placed[$name] > 1) {
                        $errors[] = self::error(
                            $at,
                            __('field placed in more than one form-field', 'nucleo'),
                            $name,
                            __('each field goes in exactly one nc/form-field', 'nucleo'),
                            'field_placed_twice'
                        );
                    }
                    if ($hasStep) {
                        $wanted = min($fieldSteps[$name], max(1, $count) - 1);
                        if (!in_array($wanted, $d['steps'], true)) {
                            $errors[] = self::error(
                                $at,
                                __('field outside the form-step of its step', 'nucleo'),
                                $name,
                                __('place the nc/form-field inside the nc/form-step of its step', 'nucleo'),
                                'field_wrong_step'
                            );
                        }
                    }
                }
            }

            if ($type === FormPieces::STEP) {
                $step = self::stepOf($child);
                if ($count === 0 ? $step !== 0 : $step >= $count) {
                    $errors[] = self::error(
                        $at,
                        __('step index out of range of settings.steps', 'nucleo'),
                        $step,
                        __('use an index from 0 to the number of steps minus one, or 0 without steps', 'nucleo'),
                        'step_out_of_range'
                    );
                }
                $stepsPlaced[$step] = ($stepsPlaced[$step] ?? 0) + 1;
                if ($stepsPlaced[$step] > 1) {
                    $errors[] = self::error(
                        $at,
                        __('step placed in more than one form-step', 'nucleo'),
                        $step,
                        __('each step index goes in exactly one nc/form-step', 'nucleo'),
                        'step_placed_twice'
                    );
                }
                if (in_array(FormPieces::STEP, $d['types'], true)) {
                    $errors[] = self::error(
                        $at,
                        __('form-step inside another form-step', 'nucleo'),
                        $step,
                        __('place the nc/form-step directly in nc/native-form', 'nucleo'),
                        'step_nested'
                    );
                }
            }

            if ($type === FormPieces::ACTIONS) {
                $actions++;
                if ($actions > 1) {
                    $errors[] = self::error(
                        $at,
                        __('more than one nc/form-actions', 'nucleo'),
                        null,
                        __('use one nc/form-actions', 'nucleo'),
                        'actions_twice'
                    );
                }
                if (in_array(FormPieces::STEP, $d['types'], true)) {
                    $errors[] = self::error(
                        $at,
                        __('nc/form-actions inside a form-step', 'nucleo'),
                        null,
                        __('place nc/form-actions outside the steps', 'nucleo'),
                        'actions_in_step'
                    );
                }
            }
        }

        foreach ($declared as $name => $type) {
            if ($type !== 'context' && !isset($placed[$name])) {
                $errors[] = self::error(
                    "$path/children",
                    __('field not placed in any form piece', 'nucleo'),
                    $name,
                    __('place one nc/form-field for each field of settings.fields, except context fields', 'nucleo'),
                    'field_not_placed'
                );
            }
        }
        for ($i = 0; $i < $count; $i++) {
            if (!isset($stepsPlaced[$i])) {
                $errors[] = self::error(
                    "$path/children",
                    __('step not placed in any form-step', 'nucleo'),
                    $i,
                    __('place one nc/form-step for each index of settings.steps', 'nucleo'),
                    'step_not_placed'
                );
            }
        }

        return $errors;
    }

    /**
     * Raccoglie tutti i discendenti del modulo con il percorso e gli antenati (tipi e indici dei passi).
     *
     * @param array<mixed> $children
     * @param list<string> $types tipi degli antenati dentro il modulo
     * @param list<int> $steps indici dei nc/form-step antenati
     * @param list<array{type:string,node:array<string,mixed>,path:string,types:list<string>,steps:list<int>}> $found
     */
    private static function collect(array $children, string $parentPath, array $types, array $steps, array &$found): void
    {
        foreach ($children as $i => $child) {
            $node = self::assoc($child);
            if (!is_string($node['type'] ?? null)) {
                continue;
            }
            $type = $node['type'];
            $path = "$parentPath/children/$i";
            $found[] = ['type' => $type, 'node' => $node, 'path' => $path, 'types' => $types, 'steps' => $steps];
            $childSteps = $steps;
            if ($type === FormPieces::STEP) {
                $childSteps[] = self::stepOf($node);
            }
            self::collect(
                is_array($node['children'] ?? null) ? $node['children'] : [],
                $path,
                [...$types, $type],
                $childSteps,
                $found,
            );
        }
    }

    /**
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private static function settings(array $node): array
    {
        return self::assoc($node['settings'] ?? null);
    }

    /**
     * Le chiavi con nome di un valore letto dal JSON; il resto (liste, valori non array) diventa vuoto.
     *
     * @return array<string,mixed>
     */
    private static function assoc(mixed $value): array
    {
        $out = [];
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    $out[$key] = $item;
                }
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $node */
    private static function stepOf(array $node): int
    {
        $step = self::settings($node)['step'] ?? null;

        return is_int($step) ? $step : 0;
    }

    private static function error(string $path, string $message, mixed $got, string $hint, string $code): ValidationError
    {
        return new ValidationError($path, $message, $got, [], $hint, $code);
    }
}
