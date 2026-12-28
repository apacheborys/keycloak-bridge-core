<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Config;

use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\Mapper\LocalKeycloakUserBridgeMapperInterface;
use InvalidArgumentException;

final readonly class UserEntityConfig
{
    /** @var class-string */
    private string $className;

    private UserEntityAttributeConfig $userIdentifierAttributeConfig;

    /** @var list<UserEntityAttributeConfig> */
    private array $attributeConfigs;

    /**
     * @param list<array{
     *  property: string,
     *  attribute_name?: string|null,
     *  jwt_claim_name?: string|null,
     *  create_if_missing?: bool,
     *  required?: array{roles?: list<string>, scopes?: list<string>}|bool|null
     * }> $attributesMap
     */
    public function __construct(
        private string $realm,
        string $className,
        private bool $roleAllowCreation = false,
        private string $rolePrefix = '',
        private string $roleSuffix = '',
        private string $mapper = LocalEntityMapper::class,
        array $attributesMap = [],
        private PropertyReaderInterface $propertyReader = new ReflectionPropertyReader(),
    ) {
        if (trim($this->realm) === '') {
            throw new InvalidArgumentException(
                sprintf('Configured realm for user entity "%s" cannot be blank.', $className),
            );
        }

        if (!class_exists($className)) {
            throw new InvalidArgumentException(
                sprintf('Configured user entity class "%s" does not exist.', $className),
            );
        }

        /** @var class-string $className */
        $this->className = $className;

        $resolvedAttributeConfigs = $this->buildAttributeConfigs(attributesMap: $attributesMap);
        $this->userIdentifierAttributeConfig = $resolvedAttributeConfigs['identifier'];
        $this->attributeConfigs = $resolvedAttributeConfigs['attributes'];
    }

    /**
     * Builds a config from the keys of the Symfony bundle's `user_entities.<class>` node, with the same defaults:
     * `attributes_map` [], `role.allow_creation` false, `role.prefix` and `role.suffix` '', `mapper`
     * LocalEntityMapper. Every framework adapter builds its configs here, so the defaults live in one place.
     *
     * @param array<array-key, mixed> $config
     *
     * @throws InvalidArgumentException on a missing realm, an unknown key or a value of the wrong type
     */
    public static function fromArray(
        string $className,
        array $config,
        PropertyReaderInterface $propertyReader = new ReflectionPropertyReader(),
    ): self {
        self::assertKnownKeys($className, 'user entity', $config, ['realm', 'attributes_map', 'role', 'mapper']);

        $realm = $config['realm'] ?? null;
        if (!is_string($realm)) {
            throw new InvalidArgumentException(
                sprintf('Configured user entity "%s" needs a "realm" string.', $className),
            );
        }

        $role = $config['role'] ?? [];
        if (!is_array($role)) {
            throw new InvalidArgumentException(sprintf('Configured "role" of "%s" must be an array.', $className));
        }

        self::assertKnownKeys($className, 'role', $role, ['allow_creation', 'prefix', 'suffix']);
        $allowCreation = $role['allow_creation'] ?? false;
        $prefix = $role['prefix'] ?? '';
        $suffix = $role['suffix'] ?? '';
        $mapper = $config['mapper'] ?? LocalEntityMapper::class;
        if (!is_bool($allowCreation) || !is_string($prefix) || !is_string($suffix) || !is_string($mapper)) {
            throw new InvalidArgumentException(sprintf(
                'Configured "role.allow_creation" of "%s" must be a boolean, and "role.prefix", "role.suffix" '
                . 'and "mapper" strings.',
                $className,
            ));
        }

        if (trim($mapper) === '') {
            throw new InvalidArgumentException(sprintf('Configured "mapper" of "%s" cannot be blank.', $className));
        }

        return new self(
            realm: $realm,
            className: $className,
            roleAllowCreation: $allowCreation,
            rolePrefix: $prefix,
            roleSuffix: $suffix,
            mapper: $mapper,
            attributesMap: self::attributesMapFromArray($className, $config['attributes_map'] ?? []),
            propertyReader: $propertyReader,
        );
    }

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getClassName(): string
    {
        return $this->className;
    }

    public function getRolePrefix(): string
    {
        return $this->rolePrefix;
    }

    public function isRoleCreationAllowed(): bool
    {
        return $this->roleAllowCreation;
    }

    public function getRoleSuffix(): string
    {
        return $this->roleSuffix;
    }

    public function getMapper(): string
    {
        return $this->mapper;
    }

    /**
     * @return list<UserEntityAttributeConfig>
     */
    public function getAttributeConfigs(): array
    {
        return $this->attributeConfigs;
    }

    public function getUserIdentifierAttributeConfig(): UserEntityAttributeConfig
    {
        return $this->userIdentifierAttributeConfig;
    }

    /**
     * @return list<string>
     */
    public function getUserIdentifierJwtClaimNames(): array
    {
        return $this->userIdentifierAttributeConfig->getJwtClaimSearchNames();
    }

    public function buildEnsureUserIdentifierAttributeDto(): EnsureUserIdentifierAttributeDto
    {
        return $this->userIdentifierAttributeConfig->buildEnsureAttributeDto();
    }

    public function buildBootstrapUserIdentifierAttributeDto(): EnsureUserIdentifierAttributeDto
    {
        return $this->userIdentifierAttributeConfig->buildEnsureAttributeDto(forceCreateIfMissing: true);
    }

    /**
     * @return array<string, string>
     */
    public function resolveMappedAttributes(object $localUser): array
    {
        $resolvedAttributes = [];
        foreach ($this->attributeConfigs as $attributeConfig) {
            $resolvedAttributes[$attributeConfig->getAttributeName()] = $attributeConfig->resolveValue($localUser);
        }

        return $resolvedAttributes;
    }

    /**
     * @param list<array{
     *  property: string,
     *  attribute_name?: string|null,
     *  jwt_claim_name?: string|null,
     *  create_if_missing?: bool,
     *  required?: array{roles?: list<string>, scopes?: list<string>}|bool|null
     * }> $attributesMap
     * @return array{identifier: UserEntityAttributeConfig, attributes: list<UserEntityAttributeConfig>}
     */
    private function buildAttributeConfigs(array $attributesMap): array
    {
        $normalizedAttributesMap = $this->normalizeAttributeMap(attributesMap: $attributesMap);

        $attributeConfigs = [];
        $identifierAttributeConfig = null;
        $seenProperties = [];
        $seenAttributeNames = [];
        foreach ($normalizedAttributesMap as $attributeConfig) {
            $resolvedAttributeConfig = new UserEntityAttributeConfig(
                className: $this->className,
                property: $attributeConfig['property'],
                attributeName: $attributeConfig['attribute_name'] ?? null,
                jwtClaimName: $attributeConfig['jwt_claim_name'] ?? null,
                createIfMissing: $attributeConfig['create_if_missing'] ?? false,
                required: $attributeConfig['required'] ?? null,
                propertyReader: $this->propertyReader,
            );

            $property = $resolvedAttributeConfig->getProperty();
            if (isset($seenProperties[$property])) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Configured attribute property "%s" is duplicated for "%s".',
                        $property,
                        $this->className,
                    ),
                );
            }
            $seenProperties[$property] = true;

            $attributeName = $resolvedAttributeConfig->getAttributeName();
            if (isset($seenAttributeNames[$attributeName])) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Configured Keycloak attribute name "%s" is duplicated for "%s".',
                        $attributeName,
                        $this->className,
                    ),
                );
            }
            $seenAttributeNames[$attributeName] = true;

            if ($resolvedAttributeConfig->isLocalUserIdProperty()) {
                $identifierAttributeConfig = $resolvedAttributeConfig;
            }

            $attributeConfigs[] = $resolvedAttributeConfig;
        }

        if (!$identifierAttributeConfig instanceof UserEntityAttributeConfig) {
            throw new InvalidArgumentException(
                sprintf(
                    'Configured identifier mapping for "%s" must use attribute property "%s".',
                    $this->className,
                    UserEntityAttributeConfig::LOCAL_USER_ID_PROPERTY,
                ),
            );
        }

        return [
            'identifier' => $identifierAttributeConfig,
            'attributes' => $attributeConfigs,
        ];
    }

    /**
     * @param list<array{
     *  property: string,
     *  attribute_name?: string|null,
     *  jwt_claim_name?: string|null,
     *  create_if_missing?: bool,
     *  required?: array{roles?: list<string>, scopes?: list<string>}|bool|null
     * }> $attributesMap
     * @return list<array{
     *  property: string,
     *  attribute_name?: string|null,
     *  jwt_claim_name?: string|null,
     *  create_if_missing?: bool,
     *  required?: array{roles?: list<string>, scopes?: list<string>}|bool|null
     * }>
     */
    private function normalizeAttributeMap(array $attributesMap): array
    {
        foreach ($attributesMap as $index => $attributeConfig) {
            if ($attributeConfig['property'] !== UserEntityAttributeConfig::LOCAL_USER_ID_PROPERTY) {
                continue;
            }

            $attributesMap[$index]['attribute_name'] ??= $this->getDefaultUserIdentifierAttributeName();
            $attributesMap[$index]['jwt_claim_name'] ??= $this->buildDefaultJwtClaimName(
                attributeName: $attributesMap[$index]['attribute_name'],
            );

            return $attributesMap;
        }

        array_unshift(
            $attributesMap,
            [
                'property' => UserEntityAttributeConfig::LOCAL_USER_ID_PROPERTY,
                'attribute_name' => $this->getDefaultUserIdentifierAttributeName(),
                'jwt_claim_name' => $this->buildDefaultJwtClaimName(
                    attributeName: $this->getDefaultUserIdentifierAttributeName(),
                ),
                'create_if_missing' => false,
                'required' => null,
            ],
        );

        return $attributesMap;
    }

    /**
     * @return list<array{
     *  property: string,
     *  attribute_name?: string|null,
     *  jwt_claim_name?: string|null,
     *  create_if_missing?: bool,
     *  required?: array{roles?: list<string>, scopes?: list<string>}|bool|null
     * }>
     */
    private static function attributesMapFromArray(string $className, mixed $attributesMap): array
    {
        if (!is_array($attributesMap) || !array_is_list($attributesMap)) {
            throw new InvalidArgumentException(
                sprintf('Configured "attributes_map" of "%s" must be a list.', $className),
            );
        }

        $normalized = [];
        foreach ($attributesMap as $attribute) {
            if (!is_array($attribute)) {
                throw new InvalidArgumentException(
                    sprintf('Each "attributes_map" entry of "%s" must be an array.', $className),
                );
            }

            self::assertKnownKeys(
                $className,
                'attributes_map entry',
                $attribute,
                ['property', 'attribute_name', 'jwt_claim_name', 'create_if_missing', 'required'],
            );
            $property = $attribute['property'] ?? null;
            $attributeName = $attribute['attribute_name'] ?? null;
            $jwtClaimName = $attribute['jwt_claim_name'] ?? null;
            $createIfMissing = $attribute['create_if_missing'] ?? false;
            $required = $attribute['required'] ?? null;
            if (
                !is_string($property)
                || ($attributeName !== null && !is_string($attributeName))
                || ($jwtClaimName !== null && !is_string($jwtClaimName))
                || !is_bool($createIfMissing)
                || ($required !== null && !is_bool($required) && !is_array($required))
            ) {
                throw new InvalidArgumentException(sprintf(
                    'An "attributes_map" entry of "%s" needs a "property" string; "attribute_name" and '
                    . '"jwt_claim_name" are strings or null, "create_if_missing" a boolean, "required" a boolean, '
                    . 'null or {roles, scopes}.',
                    $className,
                ));
            }

            /** @var array{roles?: list<string>, scopes?: list<string>}|bool|null $required checked by the attribute config */
            $normalized[] = [
                'property' => $property,
                'attribute_name' => $attributeName,
                'jwt_claim_name' => $jwtClaimName,
                'create_if_missing' => $createIfMissing,
                'required' => $required,
            ];
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<string> $known
     */
    private static function assertKnownKeys(string $className, string $node, array $values, array $known): void
    {
        $unknown = array_diff(array_map(strval(...), array_keys($values)), $known);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf(
                'Configured %s of "%s" has unknown keys: %s.',
                $node,
                $className,
                implode(', ', $unknown),
            ));
        }
    }

    private function buildDefaultJwtClaimName(string $attributeName): string
    {
        return str_replace('-', '_', $attributeName);
    }

    private function getDefaultUserIdentifierAttributeName(): string
    {
        return LocalKeycloakUserBridgeMapperInterface::DEFAULT_LOCAL_USER_ID_ATTRIBUTE_NAME;
    }
}
