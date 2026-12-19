<?php

use App\Support\Validation\CappedListValidator;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Tests\TestCase;

uses(TestCase::class);

/** The same validator Laravel would have built. */
function frameworkValidator(array $data, array $rules, array $messages = []): Validator
{
    return new Validator(app('translator'), $data, $rules, $messages);
}

it('is the validator the whole app uses', function () {
    expect(ValidatorFacade::make([], []))->toBeInstanceOf(CappedListValidator::class);
});

it('reads a cap however the rules write it', function (mixed $rules, ?int $cap) {
    expect(CappedListValidator::capOf($rules))->toBe($cap);
})->with([
    'an array' => [['required', 'array', 'min:1', 'max:1000'], 1000],
    'a string' => ['required|array|max:20', 20],
    'a rule in parts' => [['array', ['max', 5]], 5],
    'an exact size' => [['array', 'size:3'], 3],
    'a range' => [['array', 'between:2,7'], 7],
    'the lowest of two' => [['array', 'max:9', 'size:4'], 4],
    'only a minimum' => [['array', 'min:2'], null],
    'a rule object' => [[Rule::in([1])], null],
    'no rules' => [null, null],
]);

it('agrees with Laravel on a list within its cap', function (array $data) {
    $rules = ['name' => 'required', 'lines' => ['required', 'array', 'max:2'], 'lines.*.id' => ['required', 'integer'], 'lines.*.tags' => ['array', 'max:2'], 'lines.*.tags.*' => ['string']];

    $ours = ValidatorFacade::make($data, $rules);
    $theirs = frameworkValidator($data, $rules);

    expect($ours->getRules())->toBe($theirs->getRules())
        ->and($ours->errors()->toArray())->toBe($theirs->errors()->toArray());
})->with([
    'valid' => [['name' => 'A', 'lines' => [['id' => 1, 'tags' => ['a', 'b']], ['id' => 2]]]],
    'an item invalid' => [['lines' => [['id' => 'x'], ['tags' => [1]]]]],
    'no list' => [['name' => 'A']],
    'not a list' => [['name' => 'A', 'lines' => 'three or more']],
]);

it('gives a list over its cap the error it has always had, and leaves out its items', function () {
    $data = ['lines' => array_fill(0, 3, [])];
    $rules = ['name' => 'required', 'lines' => 'required|array|max:2', 'lines.*.id' => 'required'];
    $messages = ['lines.max' => 'At most :max lines.'];

    $ours = ValidatorFacade::make($data, $rules, $messages)->errors()->toArray();
    $theirs = frameworkValidator($data, $rules, $messages)->errors()->toArray();

    // The other fields are still checked.
    expect($ours)->toBe(['name' => ['The name field is required.'], 'lines' => ['At most 2 lines.']])
        ->and($theirs)->toBe($ours + ['lines.0.id' => ['The lines.0.id field is required.'], 'lines.1.id' => ['The lines.1.id field is required.'], 'lines.2.id' => ['The lines.2.id field is required.']]);
});

it('runs after() hooks only when the lists are within their caps', function () {
    $ran = 0;
    $hook = function () use (&$ran): void {
        $ran++;
    };
    $rules = ['lines' => ['array', 'max:2'], 'lines.*' => ['integer']];

    expect(ValidatorFacade::make(['lines' => [1, 2, 3]], $rules)->after($hook)->fails())->toBeTrue()->and($ran)->toBe(0)
        ->and(ValidatorFacade::make(['lines' => [1, 'x']], $rules)->after($hook)->fails())->toBeTrue()->and($ran)->toBe(1)
        ->and(ValidatorFacade::make(['lines' => [1, 2]], $rules)->after($hook)->passes())->toBeTrue()->and($ran)->toBe(2);
});

it('finds the cap of a list inside a list, of a nested field and of a conditional rule', function () {
    $nested = ValidatorFacade::make(['orders' => [['lines' => [1]], ['lines' => [1, 2, 'x']]]], ['orders' => ['array'], 'orders.*.lines' => ['array', 'max:2'], 'orders.*.lines.*' => ['integer']]);
    $field = ValidatorFacade::make(['scheme' => ['rates' => ['x', 'y']]], ['scheme.rates' => ['array', 'max:1'], 'scheme.rates.*' => ['integer']]);
    $conditional = ValidatorFacade::make(['lines' => ['x', 'y']], ['lines' => ['array', Rule::when(true, ['max:1'])], 'lines.*' => ['integer']]);

    expect(array_keys($nested->errors()->toArray()))->toBe(['orders.1.lines'])
        ->and(array_keys($field->errors()->toArray()))->toBe(['scheme.rates'])
        ->and(array_keys($conditional->errors()->toArray()))->toBe(['lines']);
});

it('lets a list over its cap through when another rule leaves the list out', function () {
    $ran = false;
    $validator = ValidatorFacade::make(
        ['kind' => 'simple', 'lines' => [1, 2, 3]],
        ['kind' => ['required'], 'lines' => ['exclude_if:kind,simple', 'array', 'max:2'], 'lines.*' => ['integer']],
    )->after(function () use (&$ran): void {
        $ran = true;
    });

    expect($validator->passes())->toBeTrue()
        ->and($ran)->toBeTrue()
        ->and($validator->validated())->toBe(['kind' => 'simple']);
});

it('still checks the other lists when the one over its cap is left out', function (mixed $id) {
    $data = ['orders' => [['type' => 'x', 'lines' => [['id' => 1], ['id' => 2]]], ['type' => 'y', 'lines' => [['id' => $id]]]]];
    $rules = ['orders.*.type' => ['required'], 'orders.*.lines' => ['exclude_if:orders.*.type,x', 'array', 'max:1'], 'orders.*.lines.*.id' => ['integer']];

    $ours = ValidatorFacade::make($data, $rules);
    $theirs = frameworkValidator($data, $rules);

    expect($ours->passes())->toBe($id === 3)
        ->and($ours->errors()->toArray())->toBe($theirs->errors()->toArray())
        ->and($ours->passes())->toBe($id === 3);

    if ($id === 3) {
        expect($ours->validated())->toEqual($theirs->validated());
    }
})->with(['valid' => [3], 'invalid' => ['text']]);

it('looks again when the data or the rules change', function () {
    $validator = ValidatorFacade::make(['lines' => [1, 2, 3]], ['lines' => ['array', 'max:2'], 'lines.*' => ['integer']]);
    expect($validator->fails())->toBeTrue();

    $validator->setData(['lines' => [1, 'x']]);
    expect($validator->fails())->toBeTrue()
        ->and(array_keys($validator->errors()->toArray()))->toBe(['lines.1']);
});
