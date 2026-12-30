<?php

namespace App\Console\Commands;

use App\Models\WebsiteEventRequest;
use App\Services\Website\Organizer\RequestSearch;
use Illuminate\Console\Command;

class IndexOrganizerContacts extends Command
{
    protected $signature = 'website:organizer-index';

    protected $description = 'Indexa contactos existentes mediante HMAC sin duplicar información personal en texto claro';

    public function handle(RequestSearch $search): int
    {
        $count = 0;
        $unreadable = 0;
        WebsiteEventRequest::orderBy('id')->chunkById(100, function ($requests) use ($search, &$count, &$unreadable) {
            foreach ($requests as $request) {
                try {
                    $search->index($request);
                    $count++;
                } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                    $unreadable++;
                }
            }
        });
        $this->info('Solicitudes indexadas: '.$count);
        if ($unreadable) {
            $this->error('Solicitudes conservadas sin indexar: '.$unreadable.'. Revisa las claves de cifrado históricas; no se modificaron sus datos.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
