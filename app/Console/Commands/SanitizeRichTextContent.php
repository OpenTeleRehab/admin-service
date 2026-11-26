<?php

namespace App\Console\Commands;

use App\Helpers\HtmlSanitizer;
use App\Models\EmailTemplate;
use App\Models\Guidance;
use App\Models\PrivacyPolicy;
use App\Models\StaticPage;
use App\Models\TermAndCondition;
use Illuminate\Console\Command;

/**
 * One-off clean-up of rich text (TinyMCE) content stored before input sanitization was added.
 */
class SanitizeRichTextContent extends Command
{
    /**
     * Models whose translatable `content` attribute holds TinyMCE HTML.
     */
    private const MODELS = [
        StaticPage::class,
        PrivacyPolicy::class,
        TermAndCondition::class,
        Guidance::class,
        EmailTemplate::class,
    ];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hi:sanitize-rich-text-content {--dry-run : Only report the records that would change}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Strip scripts and other unsafe markup from stored rich text content (all translations)';

    /**
     * The console command example helper.
     *
     * @var string
     */
    protected $help = 'php artisan hi:sanitize-rich-text-content --dry-run';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $dryRun = (bool) $this->option('dry-run');

        foreach (self::MODELS as $modelClass) {
            $changed = 0;

            // Global scopes only add ordering, which conflicts with chunkById.
            $modelClass::withoutGlobalScopes()->chunkById(100, function ($records) use (&$changed, $dryRun) {
                foreach ($records as $record) {
                    $isDirty = false;

                    foreach ($record->getTranslations('content') as $locale => $html) {
                        if (!is_string($html)) {
                            continue;
                        }

                        $clean = HtmlSanitizer::clean($html);
                        if ($clean !== $html) {
                            $record->setTranslation('content', $locale, $clean);
                            $isDirty = true;
                        }
                    }

                    if ($isDirty) {
                        $changed++;
                        $this->line(sprintf('%s #%d', class_basename($record), $record->getKey()));

                        if (!$dryRun) {
                            // Quietly: skip activity log and auto-translation side effects.
                            $record->saveQuietly();
                        }
                    }
                }
            });

            $this->info(sprintf(
                '%s: %d record(s) %s',
                class_basename($modelClass),
                $changed,
                $dryRun ? 'would be sanitized' : 'sanitized'
            ));
        }

        return self::SUCCESS;
    }
}
