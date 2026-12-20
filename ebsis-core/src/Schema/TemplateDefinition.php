<?php

declare(strict_types=1);

namespace Ebsis\Core\Schema;

final class TemplateDefinition
{
    /**
     * @param string[]                          $applicableRoles
     * @param array<int, array<string, mixed>>  $columns
     */
    public function __construct(
        public readonly string $templateId,
        public readonly string $schemaVersion,
        public readonly string $updatedAt,
        public readonly string $verificationStatus,
        public readonly string $sourceNote,
        public readonly array $applicableRoles,
        public readonly string $delimiter,
        public readonly bool $includeBom,
        public readonly string $decimalSeparator,
        public readonly bool $allowEmptyDataRows,
        public readonly array $columns,
        public readonly bool $isCustomOverride = false,
    ) {
    }

    /**
     * @return string[]
     */
    public function getHeaders(): array
    {
        $headers = [];
        foreach ($this->columns as $col) {
            $headers[] = (string) ($col['header'] ?? $col['key'] ?? '');
        }

        return $headers;
    }

    /**
     * @return string[]
     */
    public function getColumnKeys(): array
    {
        $keys = [];
        foreach ($this->columns as $col) {
            $keys[] = (string) ($col['key'] ?? $col['header'] ?? '');
        }

        return $keys;
    }

    /**
     * @return array<int, bool>
     */
    public function getNumericColumnFlags(): array
    {
        $flags = [];
        foreach ($this->columns as $col) {
            $type = (string) ($col['type'] ?? 'string');
            $flags[] = in_array($type, ['integer', 'decimal'], true);
        }

        return $flags;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            templateId: (string) ($data['template_id'] ?? ''),
            schemaVersion: (string) ($data['schema_version'] ?? '1.0.0'),
            updatedAt: (string) ($data['updated_at'] ?? ''),
            verificationStatus: (string) ($data['verification_status'] ?? 'TODO(verify-from-edevlet)'),
            sourceNote: (string) ($data['source_note'] ?? ''),
            applicableRoles: array_values((array) ($data['applicable_roles'] ?? [])),
            delimiter: (string) ($data['delimiter'] ?? ','),
            includeBom: (bool) ($data['include_bom'] ?? false),
            decimalSeparator: (string) ($data['decimal_separator'] ?? '.'),
            allowEmptyDataRows: (bool) ($data['allow_empty_data_rows'] ?? true),
            columns: array_values((array) ($data['columns'] ?? [])),
            isCustomOverride: (bool) ($data['is_custom_override'] ?? false),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'template_id' => $this->templateId,
            'schema_version' => $this->schemaVersion,
            'updated_at' => $this->updatedAt,
            'verification_status' => $this->verificationStatus,
            'source_note' => $this->sourceNote,
            'applicable_roles' => $this->applicableRoles,
            'delimiter' => $this->delimiter,
            'include_bom' => $this->includeBom,
            'decimal_separator' => $this->decimalSeparator,
            'allow_empty_data_rows' => $this->allowEmptyDataRows,
            'columns' => $this->columns,
            'is_custom_override' => $this->isCustomOverride,
        ];
    }
}
