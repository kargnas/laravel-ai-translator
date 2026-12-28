<?php

namespace Kargnas\LaravelAiTranslator\Console;

use Composer\Autoload\ClassLoader;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Kargnas\LaravelAiTranslator\Console\Concerns\RemovesJsonStrings;
use Kargnas\LaravelAiTranslator\Transformers\PHPLangTransformer;
use Kargnas\LaravelAiTranslator\Transformers\JSONLangTransformer;

class FindUnusedTranslations extends Command
{
    use RemovesJsonStrings;

    protected $signature = 'ai-translator:find-unused
        {--source=en : Source language directory to analyze}
        {--scan-path=* : Directories to scan for translation usage (default: app, bootstrap, config, database, resources, routes)}
        {--format=table : Output format (table, json, summary)}
        {--show-files : Show which files unused translations come from}
        {--f|force : Automatically delete without confirmation}';

    protected $description = 'Find unused translation keys by scanning PHP files and templates';

    protected bool $isTestEnvironment = false;

    protected array $colors = [
        'red' => "\033[31m",
        'green' => "\033[32m",
        'yellow' => "\033[33m",
        'blue' => "\033[34m",
        'magenta' => "\033[35m",
        'cyan' => "\033[36m",
        'white' => "\033[37m",
        'reset' => "\033[0m",
        'bold' => "\033[1m",
        'dim' => "\033[2m",
        'bg_green' => "\033[42m",
        'bg_blue' => "\033[44m",
        'bg_yellow' => "\033[43m",
        'bg_red' => "\033[41m",
    ];

    // The lookahead consumes nothing, so this also finds strings inside other strings.
    // A string with 100 escaped characters is data. Reading on would exceed PCRE's limits.
    private const QUOTED_STRING = <<<'REGEX'
        ~(?<translation_call>(?:\b__|\btrans(?:\(\)->get)?|\btranslator['")]*->get|\bLang::get|@lang)\(\s*+)?
        (?<!\\)(?=(?|
            '(?<text>[^'\\]*+(?:\\.[^'\\]*+){0,99}+)' |
            "(?<text>[^"\\]*+(?:\\.[^"\\]*+){0,99}+)" |
            `(?<text>[^`\\]*+(?:\\.[^`\\]*+){0,99}+)`
        )(?<concatenation>\s*+[.+])?)~xs
        REGEX;

    private const LARAVEL_LANGUAGE_FILES = ['auth', 'pagination', 'passwords', 'validation'];

    protected array $fileExtensions = [
        'php',
        'blade.php',
        'vue',
        'svelte',
        'js',
        'mjs',
        'ts',
        'jsx',
        'tsx',
    ];

    public function handle(): int
    {
        // Initialize test environment flag once
        $this->isTestEnvironment = app()->environment('testing');
        
        // Disable colors in test environment
        if ($this->isTestEnvironment) {
            $this->colors = array_fill_keys(array_keys($this->colors), '');
        }
        
        $this->displayHeader();

        $sourceLocale = $this->option('source');
        $scanPaths = $this->getScanPaths();
        $format = $this->option('format');
        
        $this->outputInfo("🔍 Analyzing translations for locale: {$this->colors['cyan']}{$sourceLocale}{$this->colors['reset']}");
        $this->outputInfo("📁 Scanning paths: {$this->colors['dim']}" . implode(', ', $scanPaths) . "{$this->colors['reset']}");
        $this->outputNewLine();

        // Step 1: Get all translation keys from language files
        $this->outputLine("📚 Loading translation keys...");
        $translationKeys = $this->getTranslationKeys($sourceLocale);
        
        if (empty($translationKeys)) {
            $this->error("No translation files found for locale '{$sourceLocale}'");
            return self::FAILURE;
        }
        
        $this->outputInfo("Found {$this->colors['green']}" . count($translationKeys) . "{$this->colors['reset']} translation keys");

        // Step 2: Scan files for translation usage
        $this->outputLine("🔍 Scanning for translation usage...");
        $usageData = $this->scanForUsedKeys($scanPaths, $translationKeys);
        $staticCount = count($usageData['quoted'] + $usageData['called']);
        $dynamicCount = count($usageData['dynamic_prefixes']);
        $this->outputInfo("Found {$this->colors['green']}{$staticCount}{$this->colors['reset']} static translation keys");
        if ($dynamicCount > 0) {
            $this->outputInfo("Found {$this->colors['cyan']}{$dynamicCount}{$this->colors['reset']} dynamic translation patterns");
        }

        // Step 3: Find unused keys
        $this->outputLine("🧹 Identifying unused translations...");
        $unusedKeys = $this->findUnusedKeys($translationKeys, $usageData);
        
        // Step 4: Display results
        $this->displayResults($unusedKeys, $translationKeys, $format);

        // Step 5: Ask about deletion if there are unused keys
        if (!empty($unusedKeys)) {
            $this->handleDeletion($unusedKeys, $sourceLocale);
        }

        return self::SUCCESS;
    }

    protected function displayHeader(): void
    {
        if ($this->isTestEnvironment) {
            return;
        }
        
        $this->newLine();
        $title = ' Laravel AI Translator - Unused Translation Finder ';
        $line = str_repeat('─', 60);
        
        $this->line($this->colors['blue'] . $line . $this->colors['reset']);
        $this->line($this->colors['blue'] . '│' . $this->colors['reset'] . 
                   str_pad($this->colors['bold'] . $title . $this->colors['reset'], 68, ' ', STR_PAD_BOTH) . 
                   $this->colors['blue'] . '│' . $this->colors['reset']);
        $this->line($this->colors['blue'] . $line . $this->colors['reset']);
        $this->newLine();
    }
    
    protected function outputInfo(string $message): void
    {
        if (!$this->isTestEnvironment) {
            $this->info($message);
        }
    }
    
    protected function outputLine(string $message): void
    {
        if (!$this->isTestEnvironment) {
            $this->line($message);
        }
    }
    
    protected function outputNewLine(): void
    {
        if (!$this->isTestEnvironment) {
            $this->newLine();
        }
    }

    protected function getScanPaths(): array
    {
        $paths = $this->option('scan-path');
        
        if (empty($paths)) {
            $paths = ['app', 'bootstrap', 'config', 'database', 'resources', 'routes'];
        }

        return array_filter($paths, function ($path) {
            if (!is_dir($path)) {
                $this->warn("Directory does not exist: {$path}");
                return false;
            }
            return true;
        });
    }

    protected function getTranslationKeys(string $locale): array
    {
        $sourceDirectory = rtrim(config('ai-translator.source_directory', 'lang'), '/');
        $localeDir = "{$sourceDirectory}/{$locale}";
        
        if (!is_dir($localeDir)) {
            return [];
        }

        $translationKeys = [];
        
        // Scan PHP files
        $phpFiles = glob("{$localeDir}/*.php");
        foreach ($phpFiles as $file) {
            try {
                $transformer = new PHPLangTransformer($file);
                $keys = $transformer->flatten();
                $filename = basename($file, '.php');
                
                foreach ($keys as $key => $value) {
                    $fullKey = "{$filename}.{$key}";
                    $translationKeys[$fullKey] = [
                        'file' => $file,
                        'key' => $key,
                        'value' => $value,
                        'type' => 'php'
                    ];
                }
            } catch (\Exception $e) {
                $this->warn("Failed to load PHP file: {$file}");
            }
        }

        // Scan JSON files
        $jsonFiles = glob("{$sourceDirectory}/*.json");
        foreach ($jsonFiles as $file) {
            $filename = basename($file, '.json');
            if ($filename === $locale) {
                try {
                    $transformer = new JSONLangTransformer($file);
                    $keys = $transformer->flatten();
                    
                    foreach ($keys as $key => $value) {
                        $translationKeys[$key] = [
                            'file' => $file,
                            'key' => $key,
                            'value' => $value,
                            'type' => 'json'
                        ];
                    }
                } catch (\Exception $e) {
                    $this->warn("Failed to load JSON file: {$file}");
                }
            }
        }

        return $translationKeys;
    }

    protected function scanForUsedKeys(array $scanPaths, array $translationKeys): array
    {
        $keysAndGroups = $translationKeys + $this->getGroups(array_keys($translationKeys));
        $usage = ['quoted' => [], 'called' => [], 'dynamic_prefixes' => []];

        $scanFile = function (string $file, bool $isAppCode) use (&$usage, $keysAndGroups): void {
            $found = $this->extractTranslationKeys($file);
            if (!$isAppCode) {
                // Config names in Laravel's packages, such as "mail.mailers", look like translation keys.
                $isLaravelKey = fn ($text) => in_array(strstr($text, '.', true), self::LARAVEL_LANGUAGE_FILES, true);
                $isSentence = fn ($text) => preg_match('/ |\.$/', $text) === 1;
                $found['quoted'] = array_filter($found['quoted'], fn ($text) => $isLaravelKey($text) || $isSentence($text), ARRAY_FILTER_USE_KEY);
                $found['dynamic_prefixes'] = array_filter($found['dynamic_prefixes'], $isLaravelKey, ARRAY_FILTER_USE_KEY);
            }

            $usage['quoted'] += array_intersect_key($found['quoted'], $keysAndGroups);
            $usage['called'] += array_intersect_key($found['called'], $keysAndGroups);
            $usage['dynamic_prefixes'] += array_filter(
                $found['dynamic_prefixes'],
                fn ($prefix) => isset($keysAndGroups[strstr($prefix, '.', true)]),
                ARRAY_FILTER_USE_KEY
            );
        };

        foreach ($this->getFilesToScan($this->getLaravelPackagesPath()) as $file) {
            $scanFile($file, false);
        }

        foreach ($scanPaths as $path) {
            $files = $this->getFilesToScan($path);

            // Process files with or without progress bar based on environment
            if ($this->isTestEnvironment) {
                foreach ($files as $file) {
                    $scanFile($file, true);
                }
            } else {
                $this->withProgressBar($files, fn (string $file) => $scanFile($file, true));
            }
        }

        $this->outputNewLine();

        return $usage;
    }

    /** @return array<string, true> "messages" and "messages.status" for the key "messages.status.active" */
    protected function getGroups(array $keys): array
    {
        $groups = [];
        foreach ($keys as $key) {
            while (($dot = strrpos((string) $key, '.')) !== false) {
                $key = substr($key, 0, $dot);
                $groups[$key] = true;
            }
        }

        return $groups;
    }

    protected function getLaravelPackagesPath(): string
    {
        return dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/laravel';
    }

    protected function getFilesToScan(string $path): array
    {
        $files = [];
        
        if (is_file($path)) {
            return [$path];
        }
        
        $languageDirectory = realpath(config('ai-translator.source_directory', 'lang'));
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS)
        );
        
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            
            $pathname = $file->getPathname();
            if ($languageDirectory && str_starts_with($file->getRealPath(), $languageDirectory.DIRECTORY_SEPARATOR)) {
                continue;
            }
            
            $filename = $file->getFilename();
            $extension = $file->getExtension();
            
            // Check for blade files specifically
            if (str_ends_with($filename, '.blade.php')) {
                $files[] = $pathname;
                continue;
            }
            
            // Check other extensions
            if (in_array($extension, $this->fileExtensions)) {
                $files[] = $pathname;
            }
        }
        
        return $files;
    }

    protected function extractTranslationKeys(string $file): array
    {
        $found = ['quoted' => [], 'called' => [], 'dynamic_prefixes' => []];
        $collect = function (array $match) use (&$found): string {
            foreach ([$match['text'], stripcslashes($match['text'])] as $text) {
                $found[$match['translation_call'] === null ? 'quoted' : 'called'][$text] = true;

                $textBeforeVariable = substr($text, 0, strcspn($text, '${%'));
                $isPrefix = $textBeforeVariable !== $text || $match['concatenation'] !== null || str_ends_with($text, '.');
                if ($isPrefix && str_contains($textBeforeVariable, '.')) {
                    $found['dynamic_prefixes'][$textBeforeVariable] = true;
                }
            }

            return '';
        };

        // Unlike preg_match_all, a callback does not hold every string of a large bundle in memory.
        $code = $this->readWithoutComments($file);
        if (preg_replace_callback(self::QUOTED_STRING, $collect, $code, flags: PREG_UNMATCHED_AS_NULL) === null) {
            throw new \RuntimeException("Could not scan {$file}: ".preg_last_error_msg());
        }

        return $found;
    }

    protected function readWithoutComments(string $file): string
    {
        $isBlade = str_ends_with($file, '.blade.php');
        if (str_ends_with($file, '.php') && !$isBlade) {
            return php_strip_whitespace($file);
        }

        $bladeComment = '/\{\{--.*?--\}\}/s';
        $htmlComment = '/<!--(?!\[if|>).*?-->/s';
        // Slashes after other text can be visible text, such as {{ $title }} // {{ $site }}.
        $scriptComment = '~(?:^|\W;|\{)\h*\K(?://\N*|/\*.*?\*/)~ms';

        $comments = match (true) {
            $isBlade => [$bladeComment, $htmlComment, $scriptComment],
            str_ends_with($file, '.vue'), str_ends_with($file, '.svelte') => [$htmlComment, $scriptComment],
            default => [$scriptComment],
        };
        $content = file_get_contents($file);

        return preg_replace($comments, '', $content) ?? $content;
    }

    protected function findUnusedKeys(array $translationKeys, array $usageData): array
    {
        $unusedKeys = array_filter($translationKeys, fn ($key) => !$this->isUsed((string) $key, $usageData), ARRAY_FILTER_USE_KEY);
        $usedKeys = array_diff_key($translationKeys, $unusedKeys);

        // "ai-translator:clean shop.menu" would also delete the used "shop.menu.home" in the other locales.
        return array_diff_key($unusedKeys, $this->getGroups(array_keys($usedKeys)));
    }

    protected function isUsed(string $key, array $usageData): bool
    {
        if (isset($usageData['quoted'][$key]) || isset($usageData['called'][$key])) {
            return true;
        }

        foreach (array_keys($this->getGroups([$key])) as $group) {
            $isWholeFile = !str_contains($group, '.');
            if (isset($usageData[$isWholeFile ? 'called' : 'quoted'][$group])) {
                return true;
            }
        }

        foreach (array_keys($usageData['dynamic_prefixes']) as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected function displayResults(array $unusedKeys, array $translationKeys, string $format): void
    {
        // In test environment, output the keys for test verification
        if ($this->isTestEnvironment) {
            if (!empty($unusedKeys)) {
                foreach (array_keys($unusedKeys) as $key) {
                    $this->line($key);
                }
            }
            
            // Output summary info for test assertions when format is 'summary'
            if ($format === 'summary') {
                $this->line('Analysis Results');
                $this->line('Total translation keys: ' . count($translationKeys));
            }
            
            return;
        }
        
        $this->outputNewLine();
        $this->line($this->colors['bg_blue'] . $this->colors['white'] . ' Analysis Results ' . $this->colors['reset']);
        $this->outputNewLine();
        
        $totalKeys = count($translationKeys);
        $unusedCount = count($unusedKeys);
        $usedCount = $totalKeys - $unusedCount;
        $usagePercentage = $totalKeys > 0 ? round(($usedCount / $totalKeys) * 100, 1) : 0;
        
        $this->line("📊 {$this->colors['bold']}Summary:{$this->colors['reset']}");
        $this->line("   Total translation keys: {$this->colors['cyan']}{$totalKeys}{$this->colors['reset']}");
        $this->line("   Used translation keys: {$this->colors['green']}{$usedCount}{$this->colors['reset']}");
        $this->line("   Unused translation keys: {$this->colors['yellow']}{$unusedCount}{$this->colors['reset']}");
        $this->line("   Usage percentage: {$this->colors['magenta']}{$usagePercentage}%{$this->colors['reset']}");
        $this->newLine();
        
        if ($unusedCount === 0) {
            $this->line("{$this->colors['green']}🎉 Great! All translation keys are being used.{$this->colors['reset']}");
            return;
        }
        
        switch ($format) {
            case 'json':
                $this->displayJsonResults($unusedKeys);
                break;
            case 'summary':
                $this->displaySummaryResults($unusedKeys);
                break;
            default:
                $this->displayTableResults($unusedKeys);
                break;
        }
        
        $this->displaySuggestions($unusedKeys);
    }

    protected function displayTableResults(array $unusedKeys): void
    {
        if (empty($unusedKeys)) {
            return;
        }
        
        $this->line("{$this->colors['yellow']}📋 Unused Translation Keys:{$this->colors['reset']}");
        $this->outputNewLine();
        
        $headers = ['Translation Key', 'Value'];
        if ($this->option('show-files')) {
            $headers[] = 'File';
        }
        
        $rows = [];
        foreach ($unusedKeys as $key => $data) {
            $value = mb_strlen($data['value']) > 50 
                ? mb_substr($data['value'], 0, 47) . '...' 
                : $data['value'];
                
            $row = [$key, $value];
            if ($this->option('show-files')) {
                $row[] = basename($data['file']);
            }
            $rows[] = $row;
        }
        
        $this->table($headers, $rows);
    }

    protected function displayJsonResults(array $unusedKeys): void
    {
        if (empty($unusedKeys)) {
            return;
        }
        
        $this->line("Unused translation keys:");
        
        // Output JSON format
        $output = [];
        foreach ($unusedKeys as $key => $data) {
            $output[$key] = $data['value'];
        }
        $this->line(json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    protected function displaySummaryResults(array $unusedKeys): void
    {
        if (empty($unusedKeys)) {
            return;
        }
        
        $groupedByFile = [];
        foreach ($unusedKeys as $key => $data) {
            $file = basename($data['file']);
            if (!isset($groupedByFile[$file])) {
                $groupedByFile[$file] = 0;
            }
            $groupedByFile[$file]++;
        }
        
        $this->line("{$this->colors['yellow']}📋 Unused Keys by File:{$this->colors['reset']}");
        foreach ($groupedByFile as $file => $count) {
            $this->line("   {$file}: {$this->colors['yellow']}{$count}{$this->colors['reset']} unused keys");
        }
    }

    protected function displaySuggestions(array $unusedKeys): void
    {
        if (empty($unusedKeys)) {
            return;
        }
        
        $this->newLine();
        $this->line($this->colors['bg_yellow'] . $this->colors['white'] . ' Cleanup Suggestions ' . $this->colors['reset']);
        $this->newLine();
        
        $this->line("🧹 {$this->colors['bold']}Consider these cleanup actions:{$this->colors['reset']}");
        $this->line("   1. Review unused keys to ensure they're truly not needed");
        $this->line("   2. Remove unused keys to reduce file size and improve maintainability");
        $this->line("   3. Check if keys are used dynamically (not detectable by static analysis)");
        $this->line("   4. Consider organizing keys into more logical groups");
        $this->newLine();
        
        if (count($unusedKeys) > 10) {
            $this->warn("⚠️  Large number of unused keys detected. Consider gradual cleanup.");
        }
        
        $this->line("💡 {$this->colors['cyan']}Tip:{$this->colors['reset']} The command will ask if you want to delete unused keys");
        $this->line("💡 {$this->colors['cyan']}Tip:{$this->colors['reset']} Use --force to delete without confirmation");
    }

    protected function handleDeletion(array $unusedKeys, string $sourceLocale): void
    {
        $totalKeys = count($unusedKeys);
        
        // If force option is not set, ask for confirmation
        if (!$this->option('force')) {
            $this->newLine();
            if (!$this->confirm("Do you want to delete {$totalKeys} unused translation keys?", false)) {
                $this->info('No action taken.');
                return;
            }
        }
        
        // Skip warnings in test environment or when force is set
        if (!$this->isTestEnvironment && !$this->option('force')) {
            $this->newLine();
            $this->line($this->colors['bg_red'] . $this->colors['white'] . ' ⚠️  WARNING - BETA FEATURE ' . $this->colors['reset']);
            $this->newLine();
            $this->warn("This feature is in BETA. Data loss may occur!");
            $this->newLine();
            
            $this->info("This will delete {$this->colors['red']}{$totalKeys}{$this->colors['reset']} unused translation keys.");
            
            if (!$this->confirm('Are you absolutely sure you want to proceed with deletion?', false)) {
                $this->info('Deletion cancelled.');
                return;
            }
        }
        
        // Create backup before deletion
        $backupDir = $this->createBackup();
        if ($backupDir) {
            $this->info("✓ Backup created at: {$this->colors['green']}{$backupDir}{$this->colors['reset']}");
        } else {
            $this->error('Failed to create backup.');
            if (!$this->option('force') && !$this->confirm('Continue without backup?', false)) {
                $this->info('Deletion cancelled.');
                return;
            }
        }
        
        if (!$this->isTestEnvironment) {
            $this->newLine();
            $this->info('Preparing to delete unused translations...');
        }
        
        $patterns = $this->prepareCleanPatterns($unusedKeys);
        
        // First, delete from source language files
        if (!$this->isTestEnvironment) {
            $this->newLine();
            $this->info("Deleting from source language ({$sourceLocale})...");
        }
        $this->deleteFromSourceLanguage($unusedKeys, $sourceLocale);
        
        // Then, delete from other languages
        if (!$this->isTestEnvironment) {
            $this->newLine();
            $this->info('Deleting from other languages...');
        }
        
        $this->deleteFromOtherJsonFiles($unusedKeys, $sourceLocale);

        if (!$this->isTestEnvironment) {
            $progressBar = $this->output->createProgressBar(count($patterns));
            $progressBar->setFormat(' %current%/%max% [%bar%] %percent:3s%% %message%');
            $progressBar->setMessage('Deleting unused keys...');
            $progressBar->start();
        }
        
        foreach ($patterns as $pattern) {
            if (!$this->isTestEnvironment) {
                $progressBar->setMessage("Deleting: {$pattern}");
            }
            $this->callSilently('ai-translator:clean', [
                'pattern' => $pattern,
                '--source' => $sourceLocale,
                '--force' => true,
                '--no-backup' => true  // Disable CleanCommand's backup as we already created one
            ]);
            if (!$this->isTestEnvironment) {
                $progressBar->advance();
            }
        }
        
        if (!$this->isTestEnvironment) {
            $progressBar->finish();
        }
        $this->newLine();
        
        $this->newLine();
        $this->line("{$this->colors['green']}✓ Successfully deleted {$totalKeys} unused translation keys.{$this->colors['reset']}");
        if ($backupDir) {
            $this->info("Backup saved at: {$backupDir}");
        }
    }
    
    /**
     * A JSON key such as "billing" or "Save now." would read as a file name or as a path in a pattern.
     */
    protected function prepareCleanPatterns(array $unusedKeys): array
    {
        return array_keys(array_filter($unusedKeys, fn ($data) => $data['type'] === 'php'));
    }

    protected function deleteFromOtherJsonFiles(array $unusedKeys, string $sourceLocale): void
    {
        $unusedJsonKeys = array_filter($unusedKeys, fn ($data) => $data['type'] === 'json');
        $sourceDirectory = rtrim(config('ai-translator.source_directory', 'lang'), '/');

        foreach (glob("{$sourceDirectory}/*.json") as $file) {
            $locale = basename($file, '.json');
            if ($locale !== $sourceLocale && !str_starts_with($locale, '_')) {
                $this->removeJsonStrings($file, fn (string $key) => isset($unusedJsonKeys[$key]));
            }
        }
    }
    
    protected function createBackup(): ?string
    {
        $sourceDirectory = rtrim(config('ai-translator.source_directory', 'lang'), '/');
        $timestamp = date('Y-m-d_H-i-s');
        $backupDir = "{$sourceDirectory}/backup-before-unused/{$timestamp}";
        
        try {
            // Create backup directory
            if (!is_dir($backupDir)) {
                if (!mkdir($backupDir, 0755, true)) {
                    return null;
                }
            }
            
            // Copy all language directories and files
            $items = glob("{$sourceDirectory}/*");
            foreach ($items as $item) {
                $basename = basename($item);
                
                // Skip backup directories
                if (str_starts_with($basename, 'backup')) {
                    continue;
                }
                
                if (is_dir($item)) {
                    // Copy directory recursively
                    $this->copyDirectory($item, "{$backupDir}/{$basename}");
                } elseif (is_file($item) && str_ends_with($basename, '.json')) {
                    // Copy JSON file
                    copy($item, "{$backupDir}/{$basename}");
                }
            }
            
            // Create info file
            $infoFile = "{$backupDir}/backup_info.txt";
            $info = "Backup created before unused translation deletion\n";
            $info .= "Date: {$timestamp}\n";
            $info .= "Command: ai-translator:find-unused\n";
            file_put_contents($infoFile, $info);
            
            return $backupDir;
            
        } catch (\Exception $e) {
            $this->error("Backup failed: " . $e->getMessage());
            return null;
        }
    }
    
    protected function copyDirectory(string $source, string $destination): void
    {
        if (!is_dir($destination)) {
            mkdir($destination, 0755, true);
        }
        
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        
        foreach ($iterator as $item) {
            $destPath = $destination . '/' . $iterator->getSubPathName();
            
            if ($item->isDir()) {
                if (!is_dir($destPath)) {
                    mkdir($destPath, 0755, true);
                }
            } else {
                copy($item, $destPath);
            }
        }
    }
    
    protected function deleteFromSourceLanguage(array $unusedKeys, string $sourceLocale): void
    {
        $sourceDirectory = rtrim(config('ai-translator.source_directory', 'lang'), '/');
        $deletedCount = 0;
        $filesModified = [];
        
        // Group keys by file
        $keysByFile = [];
        foreach ($unusedKeys as $key => $data) {
            $file = $data['file'];
            if (!isset($keysByFile[$file])) {
                $keysByFile[$file] = [];
            }
            $keysByFile[$file][$key] = $data;
        }
        
        foreach ($keysByFile as $file => $keys) {
            try {
                // Get the first key's data to determine file type
                $firstKeyData = reset($keys);
                
                if ($firstKeyData['type'] === 'php') {
                    // Handle PHP files
                    $transformer = new PHPLangTransformer($file);
                    $flat = $transformer->flatten();
                    $original = $this->unflattenArray($flat);
                    
                    foreach ($keys as $fullKey => $keyData) {
                        // Remove the file prefix from the key
                        $keyToRemove = $keyData['key'];
                        $original = $this->removeKeyFromArray($original, $keyToRemove);
                        $deletedCount++;
                    }
                    
                    // Clean up empty arrays
                    $original = $this->cleanEmptyArrays($original);
                    
                    // Save the file
                    $this->savePhpFile($file, $original);
                    $filesModified[] = basename($file);
                    
                } elseif ($firstKeyData['type'] === 'json') {
                    // Handle JSON files
                    $this->removeJsonStrings($file, fn (string $key) => isset($keys[$key]));
                    $deletedCount += count($keys);
                    $filesModified[] = basename($file);
                }
            } catch (\Exception $e) {
                $this->error("Failed to delete keys from {$file}: " . $e->getMessage());
            }
        }
        
        if ($deletedCount > 0) {
            $this->info("{$this->colors['green']}✓{$this->colors['reset']} Deleted {$deletedCount} keys from {$sourceLocale} (" . implode(', ', array_unique($filesModified)) . ")");
        }
    }
    
    protected function removeKeyFromArray(array $array, string $dot_key): array
    {
        $keys = explode('.', $dot_key);
        $current = &$array;
        
        for ($i = 0; $i < count($keys) - 1; $i++) {
            if (!isset($current[$keys[$i]])) {
                return $array;
            }
            $current = &$current[$keys[$i]];
        }
        
        unset($current[$keys[count($keys) - 1]]);
        
        return $array;
    }
    
    protected function cleanEmptyArrays(array $array): array
    {
        foreach ($array as $key => &$value) {
            if (is_array($value)) {
                $value = $this->cleanEmptyArrays($value);
                if (empty($value)) {
                    unset($array[$key]);
                }
            }
        }
        
        return $array;
    }
    
    protected function savePhpFile(string $file_path, array $data): void
    {
        $timestamp = date('Y-m-d H:i:s T');
        
        $lines = [
            "<?php\n",
            '/**',
            ' * WARNING: This is an auto-generated file.',
            ' * Do not modify this file manually as your changes will be lost.',
            " * This file was automatically modified at {$timestamp}.",
            " */\n",
            'return '.$this->arrayExport($data, 0).";\n",
        ];

        file_put_contents($file_path, implode("\n", $lines));
    }
    
    protected function arrayExport(array $array, int $level): string
    {
        $indent = str_repeat('    ', $level);
        $output = "[\n";

        $items = [];
        foreach ($array as $key => $value) {
            $formattedKey = is_int($key) ? $key : "'".str_replace("'", "\\'", $key)."'";
            if (is_array($value)) {
                $items[] = $indent."    {$formattedKey} => ".$this->arrayExport($value, $level + 1);
            } else {
                $formattedValue = "'".str_replace("'", "\\'", $value)."'";
                $items[] = $indent."    {$formattedKey} => {$formattedValue}";
            }
        }

        $output .= implode(",\n", $items);
        $output .= "\n".$indent.']';

        return $output;
    }
    
    protected function unflattenArray(array $array): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            $parts = explode('.', $key);
            $current = &$result;
            foreach ($parts as $i => $part) {
                if ($i === count($parts) - 1) {
                    $current[$part] = $value;
                } else {
                    if (!isset($current[$part]) || !is_array($current[$part])) {
                        $current[$part] = [];
                    }
                    $current = &$current[$part];
                }
            }
        }

        return $result;
    }
}