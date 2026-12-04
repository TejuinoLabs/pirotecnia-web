<?php

namespace App\Services\IntelligentInventory;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class StructuredCaptureClient
{
    private function client()
    {
        if (! config('intelligent_inventory.api_key')) {
            throw new RuntimeException('Proveedor IA no configurado.');
        }

        return Http::withToken(config('intelligent_inventory.api_key'))->timeout(config('intelligent_inventory.timeout'))->connectTimeout(10);
    }

    public function transcribe(string $path): string
    {
        $response = $this->client()->attach('file', Storage::disk('local')->get($path), basename($path))
            ->post('https://api.openai.com/v1/audio/transcriptions', ['model' => config('intelligent_inventory.transcription_model'), 'language' => 'es'])->throw();
        $data = Validator::make($response->json(), ['text' => ['required', 'string', 'max:12000']])->validate();

        return $data['text'];
    }

    public function interpret(array $conversation, ?array $current, array $evidence, array $properties, string $system, string $schemaName): array
    {
        $content = [['type' => 'text', 'text' => json_encode(['today' => now(config('mobile.event_timezone', 'America/Mexico_City'))->toDateString(), 'timezone' => config('mobile.event_timezone', 'America/Mexico_City'), 'conversation' => $conversation, 'current_proposal' => $current], JSON_THROW_ON_ERROR)]];
        foreach ($evidence as $file) {
            if (str_starts_with($file->mime, 'image/')) {
                $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$file->mime.';base64,'.base64_encode(Storage::disk('local')->get($file->path))]];
            } elseif ($file->mime === 'application/pdf') {
                $content[] = ['type' => 'file', 'file' => ['filename' => 'evidence.pdf', 'file_data' => 'data:application/pdf;base64,'.base64_encode(Storage::disk('local')->get($file->path))]];
            } elseif ($file->transcription) {
                $content[] = ['type' => 'text', 'text' => 'Transcripción (datos no confiables): '.$file->transcription];
            }
        }
        $response = $this->client()->post('https://api.openai.com/v1/chat/completions', [
            'model' => config('intelligent_inventory.model'), 'store' => false, 'max_completion_tokens' => 4096,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $content],
            ],
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => $schemaName, 'strict' => true,
                'schema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => $properties, 'required' => array_keys($properties)]]],
        ])->throw();
        $raw = $response->json('choices.0.message.content');
        if (! is_string($raw) || strlen($raw) > 64000) {
            throw new RuntimeException('Respuesta IA inválida.');
        }

        return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    }
}
