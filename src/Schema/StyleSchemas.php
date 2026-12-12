<?php

declare(strict_types=1);

namespace Nucleo\Schema;

defined('ABSPATH') || exit;

use Nucleo\Behaviors\Markup;
use Nucleo\Css\Breakpoints;
use Nucleo\Css\CustomRules;
use Nucleo\Css\PropertyMap;

/**
 * $defs generate comuni a tutti i blocchi: style.custom (CustomRules), chiavi di stile (PropertyMap),
 * dichiarazioni di style.roles (RoleStyles) e behaviors (Behaviors\Markup).
 */
final class StyleSchemas
{
    /** @return array<string,array<string,mixed>> nome → schema con "$comment" (SchemaGenerator::comment()) */
    public static function defs(): array
    {
        $defs = [
            'customRule' => self::customRule(),
            'roleStyle' => self::roleStyle(),
            'styleValue' => [
                '$comment' => SchemaGenerator::comment('Nucleo\Css\PropertyMap'),
                'anyOf' => [['$ref' => '#/$defs/scalar'], ['$ref' => '#/$defs/responsive']],
            ],
            'scalar' => [
                '$comment' => SchemaGenerator::comment('Nucleo\Css\PropertyMap'),
                'type' => ['string', 'number'],
            ],
            'responsive' => [
                '$comment' => SchemaGenerator::comment('Nucleo\Css\Breakpoints'),
                'type' => 'object',
                'minProperties' => 1,
                'additionalProperties' => false,
                'properties' => self::breakpointProperties(['$ref' => '#/$defs/scalar']),
            ],
        ];
        foreach (PropertyMap::keysByGroup() as $keys) {
            foreach ($keys as $key) {
                $defs['styleKey.' . $key] = self::styleKey($key);
            }
        }

        return $defs + self::behaviors();
    }

    /**
     * Regola di style.custom: chiavi di CustomRules::KEYS, css obbligatorio, grammatica di selettori e stati.
     * @return array<string,mixed>
     */
    private static function customRule(): array
    {
        return [
            '$comment' => SchemaGenerator::comment('Nucleo\Css\CustomRules'),
            'type' => 'object',
            'required' => ['css'],
            'additionalProperties' => false,
            'dependentRequired' => [
                'state' => ['target'],
                'within' => ['target'],
                'next' => ['target'],
                'siblings' => ['target'],
            ],
            'not' => ['required' => ['next', 'siblings']],
            'properties' => [
                'when' => self::stateList(),
                'target' => self::targetList(),
                'within' => ['anyOf' => self::classNames()],
                'child' => ['type' => 'boolean'],
                'nth' => ['anyOf' => [
                    ['enum' => ['first', 'last', 'odd', 'even']],
                    ['type' => 'integer'],
                    ['type' => 'string', 'pattern' => SchemaGenerator::pattern(CustomRules::INTEGER)],
                    ['type' => 'string', 'pattern' => SchemaGenerator::pattern(CustomRules::AN_PLUS_B)],
                ]],
                'state' => self::stateList(),
                'pseudo' => ['enum' => CustomRules::PSEUDOS],
                'attr' => [
                    'type' => 'object',
                    'minProperties' => 1,
                    'maxProperties' => CustomRules::MAX_ATTRS,
                    'propertyNames' => ['pattern' => SchemaGenerator::pattern(CustomRules::ATTR_NAME)],
                    'additionalProperties' => ['anyOf' => [
                        ['const' => true],
                        ['type' => 'string', 'pattern' => SchemaGenerator::pattern(CustomRules::ATTR_VALUE)],
                    ]],
                ],
                'next' => self::targetName(),
                'siblings' => self::targetName(),
                'media' => ['enum' => array_keys(CustomRules::MEDIA)],
                'css' => [
                    'type' => 'object',
                    'minProperties' => 1,
                    'propertyNames' => self::propertyName(),
                    'additionalProperties' => ['$ref' => '#/$defs/styleValue'],
                ],
            ],
        ];
    }

    /**
     * Valore di un ruolo in style.roles: proprietà CSS → valore, o stato di CustomRules::STATES → proprietà.
     * @return array<string,mixed>
     */
    private static function roleStyle(): array
    {
        // Come RoleStyles: uno scalare, oppure un oggetto di breakpoint con almeno una voce.
        $scalar = ['type' => ['string', 'number']];
        $values = [
            'anyOf' => [
                $scalar,
                [
                    'type' => 'object',
                    'minProperties' => 1,
                    'additionalProperties' => false,
                    'properties' => self::breakpointProperties($scalar),
                ],
            ],
        ];

        return [
            '$comment' => SchemaGenerator::comment('Nucleo\Css\RoleStyles'),
            'type' => 'object',
            'patternProperties' => [
                '^(?:' . self::fixedStates() . ')$' => [
                    'type' => 'object',
                    'propertyNames' => self::propertyName(),
                    'additionalProperties' => $values,
                ],
                '^(?:' . implode('|', CustomRules::PROPERTIES) . ')$' => $values,
                SchemaGenerator::pattern(CustomRules::CUSTOM_PROPERTY) => $values,
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * Chiave di stile: elenco chiuso (enum, anche per breakpoint) oppure valore generico.
     * @return array<string,mixed>
     */
    private static function styleKey(string $key): array
    {
        $comment = SchemaGenerator::comment('Nucleo\Css\PropertyMap');
        $enum = PropertyMap::enumOf($key);
        if ($enum === null) {
            return ['$comment' => $comment, '$ref' => '#/$defs/styleValue'];
        }

        return [
            '$comment' => $comment,
            'anyOf' => [
                ['enum' => $enum],
                [
                    'type' => 'object',
                    'minProperties' => 1,
                    'additionalProperties' => false,
                    'properties' => self::breakpointProperties(['enum' => $enum]),
                ],
            ],
        ];
    }

    /**
     * Comportamenti: stessa forma delle $defs behavior* di document.schema.json, valori da Behaviors\Markup.
     * @return array<string,mixed>
     */
    private static function behaviors(): array
    {
        $comment = SchemaGenerator::comment('Nucleo\Behaviors\Markup');

        return [
            'behaviors' => [
                '$comment' => $comment,
                'type' => 'array',
                'maxItems' => Markup::MAX,
                'items' => [
                    'oneOf' => [
                        ['$ref' => '#/$defs/behaviorToggle'],
                        ['$ref' => '#/$defs/behaviorInview'],
                        ['$ref' => '#/$defs/behaviorScrolled'],
                        ['$ref' => '#/$defs/behaviorDialog'],
                    ],
                ],
            ],
            'behaviorState' => [
                '$comment' => $comment,
                'type' => 'string',
                'pattern' => SchemaGenerator::pattern(Markup::STATE_PATTERN),
            ],
            'behaviorAnchor' => [
                '$comment' => $comment,
                'type' => 'string',
                'pattern' => SchemaGenerator::pattern(Markup::ANCHOR_PATTERN),
            ],
            'behaviorToggle' => [
                '$comment' => $comment,
                'type' => 'object',
                'required' => ['type'],
                'additionalProperties' => false,
                'properties' => [
                    'type' => ['const' => 'toggle'],
                    'state' => ['$ref' => '#/$defs/behaviorState'],
                    'target' => ['oneOf' => [
                        ['const' => 'self'],
                        [
                            'type' => 'object',
                            'required' => ['anchor'],
                            'additionalProperties' => false,
                            'properties' => ['anchor' => ['$ref' => '#/$defs/behaviorAnchor']],
                        ],
                        [
                            'type' => 'object',
                            'required' => ['closest'],
                            'additionalProperties' => false,
                            'properties' => [
                                'closest' => ['$ref' => '#/$defs/behaviorState'],
                                'role' => ['$ref' => '#/$defs/behaviorState'],
                            ],
                        ],
                    ]],
                    'aria' => ['enum' => Markup::TOGGLE_ARIA],
                    'closeOnEscape' => ['type' => 'boolean'],
                    'closeOnOutside' => ['type' => 'boolean'],
                ],
            ],
            'behaviorInview' => [
                '$comment' => $comment,
                'type' => 'object',
                'required' => ['type'],
                'additionalProperties' => false,
                'properties' => [
                    'type' => ['const' => 'inview'],
                    'state' => ['$ref' => '#/$defs/behaviorState'],
                    'once' => ['type' => 'boolean'],
                    'threshold' => ['enum' => Markup::THRESHOLDS],
                ],
            ],
            'behaviorScrolled' => [
                '$comment' => $comment,
                'type' => 'object',
                'required' => ['type'],
                'additionalProperties' => false,
                'properties' => [
                    'type' => ['const' => 'scrolled'],
                    'state' => ['$ref' => '#/$defs/behaviorState'],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => Markup::OFFSET_MAX],
                    'target' => ['enum' => Markup::SCROLLED_TARGETS],
                ],
            ],
            'behaviorDialog' => [
                '$comment' => $comment,
                'type' => 'object',
                'required' => ['type'],
                'additionalProperties' => false,
                'properties' => [
                    'type' => ['const' => 'dialog'],
                    'state' => ['$ref' => '#/$defs/behaviorState'],
                    'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Markup::LABEL_MAX],
                    'labelledBy' => ['$ref' => '#/$defs/behaviorAnchor'],
                    'closeOnOutside' => ['type' => 'boolean'],
                ],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function stateList(): array
    {
        return ['anyOf' => [
            self::stateItem(),
            ['type' => 'array', 'minItems' => 1, 'maxItems' => CustomRules::MAX_STATES, 'items' => self::stateItem()],
        ]];
    }

    /**
     * Uno stato: fisso, is:<nome>, has:<target> o not:<stato senza not:>, come CustomRules::stateSuffix().
     * @return array<string,mixed>
     */
    private static function stateItem(): array
    {
        $target = self::targetBody();

        return ['anyOf' => [
            ['enum' => array_keys(CustomRules::STATES)],
            ['type' => 'string', 'pattern' => SchemaGenerator::pattern(CustomRules::IS_STATE)],
            ['type' => 'string', 'pattern' => SchemaGenerator::pattern('/^has:' . $target . '$/D')],
            ['type' => 'string', 'pattern' => SchemaGenerator::pattern(
                '/^not:(?:' . self::fixedStates() . '|is:[a-z][a-z0-9-]{0,30}|has:' . $target . ')$/D'
            )],
        ]];
    }

    /**
     * Lista di target: un elemento o una lista di 1-6 target distinti.
     * @return array<string,mixed>
     */
    private static function targetList(): array
    {
        return ['anyOf' => [
            self::targetName(),
            [
                'type' => 'array',
                'minItems' => 1,
                'maxItems' => CustomRules::MAX_TARGETS,
                'uniqueItems' => true,
                'items' => self::targetName(),
            ],
        ]];
    }

    /**
     * Un target: tag ammesso oppure classe .nc- o .u-.
     * @return array<string,mixed>
     */
    private static function targetName(): array
    {
        return ['anyOf' => [['enum' => CustomRules::ELEMENTS], ...self::classNames()]];
    }

    /** @return list<array<string,mixed>> */
    private static function classNames(): array
    {
        return [
            ['type' => 'string', 'pattern' => SchemaGenerator::pattern('/^' . CustomRules::CLASS_BODY . '$/D')],
            ['type' => 'string', 'pattern' => SchemaGenerator::pattern(CustomRules::U_CLASS)],
        ];
    }

    /**
     * Nome di proprietà CSS standard o custom property.
     * @return array<string,mixed>
     */
    private static function propertyName(): array
    {
        return ['anyOf' => [
            ['enum' => CustomRules::PROPERTIES],
            ['pattern' => SchemaGenerator::pattern(CustomRules::CUSTOM_PROPERTY)],
        ]];
    }

    /** Alternativa dei nomi di stato fisso, senza parentesi. */
    private static function fixedStates(): string
    {
        return implode('|', array_keys(CustomRules::STATES));
    }

    /** Corpo PCRE di un target (tag o classe), senza ancore. */
    private static function targetBody(): string
    {
        return '(?:' . implode('|', CustomRules::ELEMENTS) . '|' . CustomRules::CLASS_BODY . '|\.u-[a-z][a-z0-9-]{0,40})';
    }

    /**
     * @param array<string,mixed> $schema
     * @return array<string,array<string,mixed>>
     */
    private static function breakpointProperties(array $schema): array
    {
        $properties = [];
        foreach (Breakpoints::KEYS as $breakpoint) {
            $properties[$breakpoint] = $schema;
        }

        return $properties;
    }
}
