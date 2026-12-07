<?php

use App\Providers\BankingServiceProvider;
use App\Providers\ClassificationServiceProvider;
use App\Providers\InboxServiceProvider;
use App\Providers\InsightServiceProvider;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;

/*
 * An organization can turn AI features off (Company::aiFeaturesEnabled(), the
 * switch on its settings page), and then nothing of its may reach an AI
 * service. That holds only if every AI integration asks. Each one gets its
 * client from a service provider that reads the Anthropic key, so the list of
 * files reading that key is the list of integrations: a new reader fails here
 * until it is known to respect the switch.
 */

it('knows every place that reads the Anthropic key, so each is known to respect an organization’s AI switch', function () {
    $known = [
        // Daily insight wording: DailyInsightGenerator asks insightsAiNarrationEnabled().
        InsightServiceProvider::class,
        // Receipt reading: ProcessInboxItem asks inboxOcrEnabled().
        InboxServiceProvider::class,
        // Category suggestions: ProcessInboxItem and StatementSuggestionPipeline ask inboxOcrEnabled().
        ClassificationServiceProvider::class,
        // Bank-statement import: StatementImportProcessor asks bankImportAiEnabled().
        BankingServiceProvider::class,
    ];

    $expected = collect($known)
        ->map(fn (string $class): string => 'app/'.str_replace('\\', '/', Str::after($class, 'App\\')).'.php')
        ->sort()
        ->values()
        ->all();

    $found = [];

    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        if (str_contains($file->getContents(), 'services.anthropic')) {
            $found[] = 'app/'.str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());
        }
    }

    sort($found);

    expect($found)->toBe(
        $expected,
        'A file under app/ reads the Anthropic key and is not listed here (or a listed one no longer does). '
        .'A new AI integration must do nothing for an organization whose Company::aiFeaturesEnabled() is false: '
        .'gate it on a per-organization `*Enabled()` method on Company that includes that check, test that it stays '
        .'silent with the switch off, then add its file to this list.',
    );
});

it('makes every per-organization AI opt-in on Company answer to the AI switch', function () {
    $source = file_get_contents(app_path('Models/Company.php'));

    // Every stored AI opt-in has an `…OptedIn()` reader; its `…Enabled()` twin
    // is what the rest of the app asks, and must include the master switch.
    preg_match_all('/public function (\w+)OptedIn\(\): bool/', $source, $optIns);

    expect($optIns[1])->not->toBeEmpty();

    foreach ($optIns[1] as $name) {
        // (toContain() takes needles only, so the reason rides on toBeTrue().)
        $answersToSwitch = str_contains($source, "return \$this->aiFeaturesEnabled() && \$this->{$name}OptedIn();")
            && str_contains($source, "public function {$name}Enabled(): bool");

        expect($answersToSwitch)->toBeTrue("Company::{$name}Enabled() must be aiFeaturesEnabled() && {$name}OptedIn()");
    }
});
