<?php

namespace App\Services;

use App\Models\LegalDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;

/**
 * The published legal texts. Bodies live in legal_documents (seeded from
 * resources/legal/*.md, editable by an admin); the eight open decisions live in
 * config/legal.php and are read here through the settings table, so an admin can
 * fill them without a deploy.
 *
 * A document is public only when an admin published it and none of its decisions
 * is still open. Until then it is served as a draft with noindex to admins only.
 */
final class LegalTextService
{
    public const DECISION_PREFIX = 'legal.decision.';

    public const PUBLISH_PREFIX = 'legal.published.';

    public function __construct(private readonly SlaSettings $sla) {}

    /** @return array<string, array{label: string, documents: list<string>, value: string|null}> */
    public function decisions(): array
    {
        $stored = DB::table('settings')
            ->where('key', 'like', self::DECISION_PREFIX.'%')
            ->pluck('value', 'key')
            ->map(fn ($v) => json_decode((string) $v, true))
            ->all();

        $out = [];
        foreach ((array) config('legal.decisions') as $key => $meta) {
            $value = $stored[self::DECISION_PREFIX.$key] ?? $meta['value'];
            $value = is_string($value) ? trim($value) : $value;
            $out[$key] = [
                'label' => $meta['label'],
                'documents' => array_values((array) $meta['documents']),
                'value' => ($value === null || $value === '') ? null : (string) $value,
            ];
        }

        return $out;
    }

    /** @return array<string, string> key => label, only the open ones for this document */
    public function unresolvedFor(string $documentKey): array
    {
        $out = [];
        foreach ($this->decisions() as $key => $decision) {
            if (in_array($documentKey, $decision['documents'], true) && $decision['value'] === null) {
                $out[$key] = $decision['label'];
            }
        }

        return $out;
    }

    public function isPublished(string $documentKey): bool
    {
        $raw = DB::table('settings')->where('key', self::PUBLISH_PREFIX.$documentKey)->value('value');

        return $raw !== null && json_decode((string) $raw, true) === true;
    }

    public function isPublic(string $documentKey): bool
    {
        return $this->isPublished($documentKey) && $this->unresolvedFor($documentKey) === [];
    }

    /**
     * @return array{key: string, title: string, version: int, is_published: bool, is_public: bool, is_draft: bool, unresolved: array<string, string>, html: string}|null
     */
    public function document(string $key): ?array
    {
        $doc = LegalDocument::find($key);
        if ($doc === null) {
            return null;
        }

        $unresolved = $this->unresolvedFor($key);
        $published = $this->isPublished($key);

        return [
            'key' => $doc->key,
            'title' => $doc->title,
            'version' => (int) $doc->version,
            'is_published' => $published,
            'is_public' => $published && $unresolved === [],
            'is_draft' => ! $published || $unresolved !== [],
            'unresolved' => $unresolved,
            'html' => $this->render($doc),
        ];
    }

    /** @return list<array{key: string, title: string, route: string}> */
    public function publicDocuments(): array
    {
        $out = [];
        foreach ((array) config('legal.documents') as $key => $meta) {
            if ($this->isPublic($key)) {
                $out[] = ['key' => $key, 'title' => $meta['title'], 'route' => $meta['route']];
            }
        }

        return $out;
    }

    public function render(LegalDocument $doc): string
    {
        $body = (string) $doc->body;

        foreach ((array) config('legal.setting_placeholders') as $token => $settingKey) {
            $body = str_replace($token, (string) $this->sla->get(str_replace('sla.', '', $settingKey)), $body);
        }

        $decisions = $this->decisions();
        $body = (string) preg_replace_callback('/\[\[decision:([a-z_]+)\]\]/', function (array $m) use ($decisions): string {
            $decision = $decisions[$m[1]] ?? null;
            if ($decision === null) {
                return '';
            }

            return $decision['value'] ?? '**«قرار مطلوب: '.$decision['label'].'»**';
        }, $body);

        $body = str_replace('[[version]]', (string) $doc->version, $body);

        return $this->converter()->convert($body)->getContent();
    }

    /**
     * @param  array<string, string|null>  $values  decision key => value (empty clears it)
     * @return array{before: array<string, mixed>, after: array<string, mixed>}
     */
    public function saveDecisions(array $values, ?User $actor): array
    {
        $before = $this->decisions();

        foreach ($values as $key => $value) {
            if (! array_key_exists($key, $before)) {
                continue;
            }

            $value = trim((string) $value);
            DB::table('settings')->updateOrInsert(
                ['key' => self::DECISION_PREFIX.$key],
                ['value' => json_encode($value === '' ? null : $value), 'updated_by' => $actor?->id, 'updated_at' => now()],
            );
        }

        return ['before' => $before, 'after' => $this->decisions()];
    }

    /** @return array{before: array<string, bool>, after: array<string, bool>} */
    public function publish(string $documentKey, bool $published, ?User $actor): array
    {
        $before = ['published' => $this->isPublished($documentKey)];

        DB::table('settings')->updateOrInsert(
            ['key' => self::PUBLISH_PREFIX.$documentKey],
            ['value' => json_encode($published), 'updated_by' => $actor?->id, 'updated_at' => now()],
        );

        return ['before' => $before, 'after' => ['published' => $published]];
    }

    private function converter(): MarkdownConverter
    {
        static $converter = null;

        if ($converter === null) {
            $environment = new Environment([
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
            ]);
            $environment->addExtension(new CommonMarkCoreExtension);
            $environment->addExtension(new GithubFlavoredMarkdownExtension);
            $converter = new MarkdownConverter($environment);
        }

        return $converter;
    }
}
