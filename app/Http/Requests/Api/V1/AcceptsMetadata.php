<?php

namespace App\Http\Requests\Api\V1;

use App\Support\Api\RecordMetadata;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Accepts `metadata` on a create or an update ({@see RecordMetadata}). Every
 * Store and Update request uses it, and so does that of an action that creates
 * a record (a refund, a fulfilment); MetadataCoverageTest fails on one that
 * doesn't.
 *
 * Checked after the request's own rules, so its errors come back with theirs.
 * It is not one of the rules, and so not in validated(): the controllers hand
 * that to the Save actions, which must not see it.
 *
 * @mixin FormRequest
 */
trait AcceptsMetadata
{
    protected function createDefaultValidator(Factory $factory): ValidatorContract
    {
        $validator = parent::createDefaultValidator($factory);

        $validator->after(fn (Validator $validator) => RecordMetadata::validate($validator, $this));

        return $validator;
    }
}
