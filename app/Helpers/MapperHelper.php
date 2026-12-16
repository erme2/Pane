<?php

namespace App\Helpers;

use App\Exceptions\SystemException;
use App\Exceptions\ValidationException;
use App\Mappers\AbstractMapper;
use App\Models\Field;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Helper for App/Mappers.
 */
trait MapperHelper
{
    use CoreHelper;

    /**
     * checks if the field is required and updates the rules array
     */
    public function checkIfRequired(array $rules, Field $field): array
    {
        if (! $field->nullable) {
            $rules[] = 'required';
        }

        return $rules;
    }

    /**
     * Extract data from model to an object (entity)
     *
     * @return \stdClass
     *
     * @throws SystemException
     * @throws \JsonException
     */
    public function extractFromModel(Model $model): object
    {
        $return = new \stdClass;
        foreach ($this->getFields($this->name) as $field) {
            // a stored NULL is a cleared nullable field: return null rather than coerce it (Pane#242)
            $name = $field->getAttribute('name');
            if ($field->getAttribute('type') !== 'password' && $model->getAttribute($name) === null) {
                $return->{$name} = null;

                continue;
            }
            switch ($field->type) {
                case 'array':
                    $return->{$field->name} = json_decode($model->{$field->name}, true, 512, JSON_THROW_ON_ERROR);
                    break;
                case 'json':
                    $return->{$field->name} = json_decode($model->{$field->name}, false, 512, JSON_THROW_ON_ERROR);
                    break;
                case 'boolean':
                    $return->{$field->name} = (bool) $model->{$field->name};
                    break;
                case 'date':
                    $return->{$field->name} = new \DateTime($model->{$field->name});
                    break;
                case 'number':
                    $return->{$field->name} = (float) $model->{$field->name};
                    break;
                case 'password':
                    $return->{$field->name} = AbstractMapper::PASSWORD_REPLACEMENT;
                    break;
                case 'string':
                case 'text':
                    $return->{$field->name} = (string) $model->{$field->name};
                    break;
                default:
                    throw new SystemException("Unknown field type: $field->type");
            }
        }

        return $return;
    }

    /**
     * fills the model with data
     *
     * @param  bool  $isCreate
     *
     * @throws SystemException
     * @throws ValidationException
     */
    public function fillModel(Model $model, array $data): Model
    {
        foreach ($this->getFields($this->name) as $field) {
            // an explicit null clears a nullable field on an existing row (Pane#242); passwords are never cleared
            $name = $field->getAttribute('name');
            if (array_key_exists($name, $data) && $data[$name] === null && $model->exists
                && ! $field->getAttribute('primary') && $field->getAttribute('nullable')
                && $field->getAttribute('type') !== 'password') {
                $model->{$name} = null;

                continue;
            }
            if (isset($data[$field->name]) && (! $field->primary)) {
                switch ($field->type) {
                    case 'array':
                        $model->{$field->name} = (string) json_encode($data[$field->name]);
                        break;
                    case 'json':
                        $model->{$field->name} = (string) json_encode(
                            json_decode($data[$field->name], false, 512, JSON_THROW_ON_ERROR)
                        );
                        break;
                    case 'boolean':
                        $model->{$field->name} = (bool) $data[$field->name];
                        break;
                    case 'date':
                        $timestamp = strtotime((string) $data[$field->name]);
                        if ($timestamp === false) {
                            throw new ValidationException([$field->name => ['The '.$field->name.' is not a valid date.']]);
                        }
                        $model->{$field->name} = date('Y-m-d H:i:s', $timestamp);
                        break;
                    case 'number':
                        $model->{$field->name} = (float) $data[$field->name];
                        break;
                    case 'password':
                        $model->{$field->name} = bcrypt($data[$field->name]);
                        break;
                    case 'string':
                    case 'text':
                        $model->{$field->name} = (string) $data[$field->name];
                        break;
                    default:
                        throw new SystemException("Unknown field type: $field->type");
                }
            }
        }

        return $model;
    }

    /**
     * search for additional validation rules and updates the rules array
     *
     * @throws SystemException
     */
    public function getAdditionalValidationRules(array $rules, Field $field): array
    {
        $fieldSpecificRules = $field->getValidationFields($field);

        foreach ($fieldSpecificRules as $validationField) {
            $type = $validationField->getValidationType();

            // screened text is checked by TextScreener after validation, not by a Laravel rule (Pane#175)
            if ($type->name === 'screened') {
                continue;
            }

            $rules[] = match ($type->name) {
                'exists', 'max', 'min', 'unique' => $type->name.':'.$validationField->value,
                'email' => $validationField->value ? 'email:'.$validationField->value : 'email:dns',
                'array', 'json', 'string', => $type->name,
                default => throw new SystemException("Validation rule not found for $type->name"),
            };
        }

        return $rules;
    }

    /**
     * get the fields of a table
     */
    public function getFields(?string $name = null): Collection
    {
        $name = $name ?: $this->name;

        return new Field()->getFields(Str::snake($name));
    }

    /**
     * checks for the field type and updates the rules array
     *
     * @throws SystemException
     */
    public function getTypeRules(array $rules, Field $field): array
    {
        if ($field->type) {
            switch ($field->type) {
                case 'array':
                case 'boolean':
                case 'date':
                case 'email':
                case 'json':
                    $rules[] = $field->type;
                    break;
                case 'number':
                    $rules[] = 'numeric';
                    break;
                case 'password':
                case 'string':
                case 'text':
                    $rules[] = 'string';
                    break;
                default:
                    throw new SystemException("Validation rule not found for $field->type");
            }

            return $rules;
        }
        throw new SystemException('Invalid field type');
    }

    /**
     * Get validation messages for model
     *
     * @param  bool  $withPrimary
     *
     * @throws SystemException
     */
    public function getValidationMessages(bool $isCreate): array
    {
        $return = [];
        foreach ($this->getFields($this->name) as $field) {
            // skipping primary on create calls
            if ($isCreate && (bool) $field->primary === true) {
                continue;
            }
            // we will not update passwords, so we will not validate them on update calls
            if ($field->type === 'password' && ! $isCreate) {
                continue;
            }
            // walking through the validation fields
            foreach ($field->getValidationFields($field) as $validationField) {
                $type = $validationField->getValidationType();
                if (! empty($validationField->message)) {
                    $return["$field->name.$type->name"] = $validationField->message;
                }
            }
        }

        return $return;
    }

    /**
     * Get validation rules or messages for model
     *
     * @throws SystemException
     */
    public function getValidationRules(bool $isCreate, bool $onlyPrimary = false): array
    {
        $array = [];
        $return = [];

        /** @var $field Field */
        foreach ($this->getFields($this->name) as $field) {
            if ($field->primary) {
                // skipping primary fields on create calls
                if ($isCreate) {
                    continue;
                }
                // primary fields are always required
                $array[$field->name][] = 'required';

                // primary field type
                if ($field->type === 'number') {
                    $array[$field->name][] = 'numeric';
                }
            }

            // if $onlyPrimary is true, only primary fields will be included
            if ($onlyPrimary) {
                continue;
            }

            // passwords will not be updated so we will not validate them on update calls
            if (! $isCreate && $field->type === 'password') {
                continue;
            }

            // checking if the field is required (!nullable)
            $array[$field->name] = $this->checkIfRequired($array[$field->name] ?? [], $field);

            // on update a nullable field can be cleared by sending null (Pane#242)
            if (! $isCreate && ! $field->getAttribute('primary') && $field->getAttribute('nullable')) {
                $array[$field->getAttribute('name')][] = 'nullable';
            }

            // checking for some more validation rules
            $array[$field->name] = $this->getAdditionalValidationRules($array[$field->name] ?? [], $field);

            // checking for the field type
            $array[$field->name] = $this->getTypeRules($array[$field->name] ?? [], $field);
        }

        return $this->getValidationRulesInLaravelFormat($array, $return);
    }

    /**
     * Get indexable fields for model
     */
    public function getIndexableFields(): array
    {
        $return = [];
        // * @var $field Field */
        foreach ($this->getFields($this->name) as $field) {
            if ($field->index || $field->primary || $field->sortable || $field->hasValidation('unique')) {
                $return[] = $field->name;
            }
        }

        return $return;
    }

    /**
     * format the validation rules in a way that Laravel can understand
     */
    public function getValidationRulesInLaravelFormat(array $data, array $return): array
    {
        foreach ($data as $key => $value) {
            if (! empty($value)) {
                $return[$key] = implode('|', array_unique($value));
            }
        }

        return $return;
    }
}
