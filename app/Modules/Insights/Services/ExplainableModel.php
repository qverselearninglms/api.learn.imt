<?php

namespace App\Modules\Insights\Services;

use App\Modules\Insights\Support\ModelCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Logistic scoring with per-input explanations (2026-12-14).
 *
 * score = sigmoid(bias + Σ weight × (input − centre)); each term is that
 * input's contribution, so the biggest positive terms are the reasons a
 * score is high. Small, fast, runs on the existing server, and every
 * number on the monitoring page can be traced back to an input.
 */
final class ExplainableModel
{
    /** @var array<string, array{version: string, bias: float, weights: array, centres: array, source: string}> */
    private array $cache = [];

    /** The ACTIVE model for a kind, creating the expert-weights version on first use. */
    public function active(string $kind): array
    {
        if (isset($this->cache[$kind])) return $this->cache[$kind];
        $row = DB::table('insight_models')->where('kind', $kind)->where('status', 'ACTIVE')->orderByDesc('id')->first();
        if (!$row) {
            $default = ModelCatalog::defaultWeights($kind);
            $id = DB::table('insight_models')->insertGetId(['kind' => $kind, 'version' => strtolower($kind).'-v1-default', 'weights' => json_encode($default),
                'metrics' => json_encode(['note' => 'Expert starting weights; replaced automatically once enough real outcomes exist.']), 'status' => 'ACTIVE', 'source' => 'DEFAULT', 'trained_at' => now()]);
            $row = DB::table('insight_models')->find($id);
        }
        $w = json_decode($row->weights, true);
        return $this->cache[$kind] = ['version' => $row->version, 'bias' => (float) $w['bias'], 'weights' => $w['weights'], 'centres' => $w['centres'], 'source' => $row->source];
    }

    public function forget(): void { $this->cache = []; }

    /** @return array{score: float, level: string, reasons: list<array{feature: string, text: string, impact: float}>, version: string} */
    public function score(string $kind, array $features): array
    {
        $model = $this->active($kind);
        [$z, $contrib] = $this->linear($model, $features);
        $score = 1 / (1 + exp(-$z));
        $def = ModelCatalog::get($kind)['features'];
        arsort($contrib);
        $reasons = [];
        foreach ($contrib as $name => $impact) {
            if ($impact <= 0.05 || count($reasons) >= 3) break;
            $reasons[] = ['feature' => $name, 'text' => $def[$name]['up'], 'impact' => round($impact, 3)];
        }
        // Low scores still get an explanation: what is keeping the risk down.
        if ($reasons === []) {
            asort($contrib);
            foreach ($contrib as $name => $impact) {
                if ($impact >= -0.05 || count($reasons) >= 2) break;
                $reasons[] = ['feature' => $name, 'text' => $def[$name]['down'], 'impact' => round($impact, 3)];
            }
        }

        return ['score' => round($score, 4), 'level' => ModelCatalog::level($score), 'reasons' => $reasons, 'version' => $model['version']];
    }

    /** @return array{0: float, 1: array<string, float>} */
    private function linear(array $model, array $features): array
    {
        $z = $model['bias']; $contrib = [];
        foreach ($model['weights'] as $name => $w) {
            $x = (float) ($features[$name] ?? $model['centres'][$name]);
            $contrib[$name] = $w * ($x - $model['centres'][$name]);
            $z += $contrib[$name];
        }
        return [$z, $contrib];
    }

    /**
     * Learn new weights from labelled snapshots (L2-regularised logistic
     * regression, plain gradient descent). The new model only replaces the
     * active one when it predicts the held-out 20% at least as well, so a
     * bad batch of data can never make predictions worse.
     *
     * @return array{status: string, message: string, metrics?: array}
     */
    public function train(string $kind, int $minRows): array
    {
        $rows = DB::table('insight_training_rows')->where('kind', $kind)->whereNotNull('label')->orderByDesc('id')->limit(20000)->get(['id', 'features', 'label']);
        $positives = $rows->where('label', 1)->count();
        $negatives = $rows->count() - $positives;
        if ($rows->count() < $minRows || $positives < 10 || $negatives < 10) {
            return ['status' => 'WAITING', 'message' => "Needs at least $minRows labelled outcomes with 10 of each kind; has {$rows->count()} ($positives positive)."];
        }
        $names = array_keys(ModelCatalog::get($kind)['features']);
        $data = $rows->map(fn ($r) => ['x' => json_decode($r->features, true), 'y' => (int) $r->label, 'test' => crc32((string) $r->id) % 5 === 0])->all();
        $train = array_values(array_filter($data, fn ($d) => !$d['test']));
        $test = array_values(array_filter($data, fn ($d) => $d['test']));

        // Centres = training means, so weights read as "above/below average".
        $centres = [];
        foreach ($names as $n) $centres[$n] = array_sum(array_map(fn ($d) => (float) ($d['x'][$n] ?? 0.5), $train)) / max(1, count($train));
        $w = array_fill_keys($names, 0.0); $b = log(max(1, $positives) / max(1, $negatives));
        $lr = 0.5; $l2 = 0.01; $m = count($train);
        for ($epoch = 0; $epoch < 400; $epoch++) {
            $gw = array_fill_keys($names, 0.0); $gb = 0.0;
            foreach ($train as $d) {
                $z = $b; foreach ($names as $n) $z += $w[$n] * ((float) ($d['x'][$n] ?? $centres[$n]) - $centres[$n]);
                $err = 1 / (1 + exp(-$z)) - $d['y'];
                $gb += $err;
                foreach ($names as $n) $gw[$n] += $err * ((float) ($d['x'][$n] ?? $centres[$n]) - $centres[$n]);
            }
            $b -= $lr * $gb / $m;
            foreach ($names as $n) $w[$n] -= $lr * ($gw[$n] / $m + $l2 * $w[$n]);
        }
        $candidate = ['version' => 'candidate', 'bias' => $b, 'weights' => $w, 'centres' => $centres, 'source' => 'TRAINED'];
        $current = $this->active($kind);
        $newMetrics = $this->evaluate($candidate, $test) + ['rows' => count($data), 'train_rows' => count($train), 'test_rows' => count($test), 'positives' => $positives];
        $oldMetrics = $this->evaluate($current, $test);
        $better = $newMetrics['auc'] >= $oldMetrics['auc'] + ($current['source'] === 'DEFAULT' ? 0.0 : 0.005);
        $version = strtolower($kind).'-'.now()->format('Ymd-His');
        DB::transaction(function () use ($kind, $version, $b, $w, $centres, $newMetrics, $oldMetrics, $better) {
            if ($better) DB::table('insight_models')->where('kind', $kind)->where('status', 'ACTIVE')->update(['status' => 'RETIRED']);
            DB::table('insight_models')->insert(['kind' => $kind, 'version' => $version, 'weights' => json_encode(['bias' => $b, 'weights' => $w, 'centres' => $centres]),
                'metrics' => json_encode($newMetrics + ['previous_auc' => $oldMetrics['auc']]), 'status' => $better ? 'ACTIVE' : 'REJECTED', 'source' => 'TRAINED', 'trained_at' => now()]);
        });
        $this->forget();

        return ['status' => $better ? 'PROMOTED' : 'KEPT_CURRENT', 'message' => $better
            ? "New model $version is better (AUC {$newMetrics['auc']} vs {$oldMetrics['auc']}) and is now active."
            : "New model was not better (AUC {$newMetrics['auc']} vs {$oldMetrics['auc']}); the current model stays.", 'metrics' => $newMetrics];
    }

    /** AUC (chance of ranking a real positive above a real negative), accuracy at 0.5, and the base rate. */
    private function evaluate(array $model, array $test): array
    {
        if ($test === []) return ['auc' => 0.5, 'accuracy' => 0.0, 'base_rate' => 0.0];
        $scored = array_map(function ($d) use ($model) { [$z] = $this->linear($model, $d['x']); return ['p' => 1 / (1 + exp(-$z)), 'y' => $d['y']]; }, $test);
        $pos = array_values(array_filter($scored, fn ($s) => $s['y'] === 1));
        $neg = array_values(array_filter($scored, fn ($s) => $s['y'] === 0));
        $auc = 0.5;
        if ($pos && $neg) {
            usort($scored, fn ($a, $b) => $a['p'] <=> $b['p']);
            $rankSum = 0; foreach ($scored as $i => $s) if ($s['y'] === 1) $rankSum += $i + 1;
            $auc = ($rankSum - count($pos) * (count($pos) + 1) / 2) / (count($pos) * count($neg));
        }
        $correct = count(array_filter($scored, fn ($s) => ($s['p'] >= 0.5 ? 1 : 0) === $s['y']));

        return ['auc' => round($auc, 3), 'accuracy' => round($correct / count($scored), 3), 'base_rate' => round(count($pos) / count($scored), 3)];
    }
}
