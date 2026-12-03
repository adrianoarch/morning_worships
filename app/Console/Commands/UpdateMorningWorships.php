<?php

namespace App\Console\Commands;

use App\Models\MorningWorship;
use App\Models\User;
use App\Notifications\NewWorshipNotification;
use App\Traits\VttTextExtractor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Console\Helper\ProgressBar;

class UpdateMorningWorships extends Command
{
    use VttTextExtractor;

    protected $signature = 'worships:update';
    protected $description = 'Atualiza a lista de adorações matinais do JW.org';

    private $apiUrl = 'https://b.jw-cdn.org/apis/mediator/v1/categories/T/VODPgmEvtMorningWorship?detailed=1&mediaLimit=0&clientType=www';

    public function handle()
    {
        $this->info('Iniciando atualização das adorações matinais...');

        try {
            $response = Http::get($this->apiUrl);
            $data = $response->json();
            $items = $data['category']['media'] ?? [];

            $newCount = 0;
            $subtitlesDownloaded = 0;
            $subtitlesSkipped = 0;

            $bar = $this->output->createProgressBar(count($items));
            $bar->setFormat(' %current%/%max% [%bar%] %percent:3s%% %elapsed:6s%');
            $bar->start();

            foreach ($items as $item) {
                $video720p = collect($item['files'])->firstWhere('label', '720p');
                $image = $item['images']['lss']['lg'] ?? null;
                $subtitle = $video720p['subtitles'] ?? null;

                // Busca ou instancia o registro preservando os metadados anteriores de legenda
                $morningWorship = MorningWorship::firstOrNew(['guid' => $item['guid']]);
                $previousSubtitle = $morningWorship->exists ? $morningWorship->subtitles : null;

                $morningWorship->fill([
                    'natural_key' => $item['languageAgnosticNaturalKey'],
                    'title' => $item['title'],
                    'description' => $item['description'],
                    'first_published' => $item['firstPublished'],
                    'duration' => $item['duration'],
                    'duration_formatted' => $item['durationFormattedMinSec'],
                    'video_url' => $video720p['progressiveDownloadURL'] ?? null,
                    'image_url' => $image,
                    'subtitles' => $subtitle,
                ]);
                $morningWorship->save();

                if ($morningWorship->wasRecentlyCreated) {
                    $newCount++;
                    $this->writeAboveProgressBar($bar, fn () => $this->info("Nova adoração encontrada: {$morningWorship->title}"));
                    $usersToNotify = User::where('receives_email_notification', true)->get();
                    Notification::send($usersToNotify, new NewWorshipNotification($morningWorship));
                }

                // Só baixa/processa a legenda se ela for nova, estiver vazia ou tiver sofrido alteração
                if ($video720p && isset($video720p['subtitles']['url'])) {
                    if ($this->shouldDownloadSubtitle($morningWorship, $previousSubtitle, $subtitle)) {
                        $subtitleUrl = $video720p['subtitles']['url'];

                        try {
                            // Configure HTTP client with proper timeouts and retries
                            $subResponse = Http::timeout(30)
                                ->retry(3, 1000) // 3 retries with 1 second delay
                                ->withHeaders([
                                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36'
                                ])
                                ->get($subtitleUrl);

                            if ($subResponse->successful()) {
                                $vttContent = $subResponse->body();
                                $cleanText = $this->extractTextFromVtt($vttContent);
                                $morningWorship->update(['subtitles_text' => $cleanText]);
                                $subtitlesDownloaded++;
                            } else {
                                $this->writeAboveProgressBar($bar, fn () => $this->warn("Falha ao baixar legenda para {$item['guid']}: HTTP {$subResponse->status()}"));
                            }
                        } catch (\Exception $e) {
                            $this->writeAboveProgressBar($bar, fn () => $this->error("Erro ao processar legenda para {$item['guid']}: " . $e->getMessage()));
                        }
                    } else {
                        $subtitlesSkipped++;
                    }
                }

                $bar->advance();
            }

            $bar->finish();
            $this->newLine();
            $this->info("Atualização concluída com sucesso! ({$newCount} novas, {$subtitlesDownloaded} legendas atualizadas, {$subtitlesSkipped} legendas ignoradas)");
        } catch (\Exception $e) {
            $this->error('Erro ao atualizar adorações: ' . $e->getMessage());
        }
    }

    /**
     * Determina se a legenda precisa ser baixada e extraída novamente.
     */
    public function shouldDownloadSubtitle(MorningWorship $morningWorship, ?array $previousSubtitle, ?array $newSubtitle): bool
    {
        if (empty($newSubtitle['url'])) {
            return false;
        }

        if ($morningWorship->wasRecentlyCreated || blank($morningWorship->subtitles_text)) {
            return true;
        }

        return ($previousSubtitle['url'] ?? null) !== ($newSubtitle['url'] ?? null)
            || ($previousSubtitle['checksum'] ?? null) !== ($newSubtitle['checksum'] ?? null)
            || ($previousSubtitle['modifiedDatetime'] ?? null) !== ($newSubtitle['modifiedDatetime'] ?? null);
    }

    private function writeAboveProgressBar(ProgressBar $bar, callable $callback): void
    {
        $bar->clear();
        $callback();
        $bar->display();
    }
}
