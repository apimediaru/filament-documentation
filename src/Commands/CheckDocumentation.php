<?php

namespace ApiMedia\Documentation\Commands;

use ApiMedia\Documentation\DocumentationCatalog;
use Illuminate\Console\Command;
use Throwable;

class CheckDocumentation extends Command
{
    protected $signature = 'documentation:check';

    protected $description = 'Validate discovered documentation sources, translations, and links';

    public function handle(DocumentationCatalog $catalog): int
    {
        try {
            $catalog->validate();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Documentation is valid.');

        return self::SUCCESS;
    }
}
