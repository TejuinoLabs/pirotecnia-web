<?php

namespace App\Services\Website;

use App\Models\User;
use App\Models\WebsiteContent;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Support\Facades\DB;

class CorporateWebsiteSeed
{
    public function run(User $actor): int
    {
        app(AuthorizationService::class)->authorize($actor, 'settings.manage');

        return DB::transaction(function () use ($actor) {
            $count = 0;
            foreach ($this->records() as $record) {
                $query = WebsiteContent::where('section', $record['section']);
                if (! in_array($record['section'], PublicWebsiteService::SINGLETONS, true)) {
                    $query->where('title', $record['title']);
                }
                $existing = $query->lockForUpdate()->first();
                if ($existing) {
                    // Add newly supported corporate fields without replacing any edited value.
                    $payload = array_replace($record['payload'] ?? [], $existing->payload ?? []);
                    if ($payload === ($existing->payload ?? [])) {
                        continue;
                    }
                    $record = $existing->only(['id', 'revision', 'section', 'title', 'body', 'publication_evidence']) + ['payload' => $payload];
                }
                app(WebsiteContentService::class)->save($actor, $record + ['revision' => 0, 'action' => 'draft', 'publication_evidence' => 'Información suministrada por el propietario, 2026-12-11. Verificar vigencia y documentación antes de publicar.']);
                $count++;
            }

            return $count;
        });
    }

    public function records(): array
    {
        $records = [
            ['section' => 'general', 'payload' => [
                'about_title' => 'Una historia de familia que comenzó en 2007',
                'about_body' => "La historia de Pirotecnia San Rafael comenzó en 2007, con la ilusión de unos niños que, movidos por la curiosidad y las ganas de emprender, decidieron iniciar su propio negocio vendiendo dulces.\n\nCon la llegada de la temporada decembrina, surgió una nueva idea: incorporar los tradicionales cuetitos, aquellos que durante generaciones han acompañado las celebraciones mexicanas.\n\nLo que comenzó como una pequeña aventura fue creciendo gracias al esfuerzo, la dedicación y el compromiso de la familia.\n\nCon el paso de los años, aquella iniciativa se transformó en una empresa familiar colimense que ha incorporado nuevas tecnologías, profesionalizado sus servicios y fortalecido sus procesos de seguridad.\n\nActualmente, Pirotecnia San Rafael conserva la misma esencia con la que comenzó su historia: las ganas de crecer, el trabajo en familia y la ilusión de acompañar los grandes momentos de las personas.\n\nLo que comenzó como el sueño de unos niños, hoy es una empresa familiar que ilumina grandes momentos.",
                'mission' => 'Crear experiencias memorables mediante espectáculos pirotécnicos profesionales, trabajando con responsabilidad, calidad, personal capacitado y un compromiso permanente con la seguridad y el cumplimiento normativo.',
                'vision' => 'Consolidarnos como una empresa referente en el estado de Colima por la calidad de nuestros servicios, la innovación tecnológica, la profesionalización de nuestro equipo y la confianza de nuestros clientes.',
                'values' => "Seguridad\nFamilia\nInnovación\nCalidad\nConfianza\nProfesionalismo", 'founded' => '2007', 'coverage' => 'Estado de Colima, México',
            ]],
            ['section' => 'contact', 'payload' => ['contact_phone' => '523121034666', 'contact_address' => 'Autopista Guadalajara-Colima, km 137+600, Cuauhtémoc, Colima']],
            ['section' => 'departments', 'title' => 'Eventos', 'payload' => ['phone' => '523121034666']],
            ['section' => 'departments', 'title' => 'Mayoreos', 'payload' => ['phone' => '523123094127']],
            ['section' => 'departments', 'title' => 'Juguetería', 'payload' => ['phone' => '523121769109']],
            ['section' => 'hours', 'title' => 'Horario habitual', 'payload' => ['opens' => '10:00', 'closes' => '14:00', 'opens_second' => '16:00', 'closes_second' => '19:00']],
            ['section' => 'hours', 'title' => 'Horario de diciembre', 'payload' => ['month' => '12', 'opens' => '10:00', 'closes' => '19:00']],
            ['section' => 'locations', 'title' => 'Matriz', 'payload' => ['address' => 'Autopista Guadalajara-Colima, km 137+600, Cuauhtémoc, Colima', 'kind' => 'matriz', 'parking' => 'si']],
            ['section' => 'claims', 'title' => 'Permiso general 2610', 'body' => 'Fabricación, comercialización y espectáculos pirotécnicos profesionales. Permiso general número 2610.', 'payload' => []],
            ['section' => 'claims', 'title' => 'Técnicos certificados', 'body' => 'Personal técnico certificado, formación continua y mejora tecnológica permanente.', 'payload' => []],
            ['section' => 'social', 'title' => 'Facebook', 'payload' => ['url' => 'https://www.facebook.com/pirotecniasanrafae']],
            ['section' => 'social', 'title' => 'Instagram', 'payload' => ['url' => 'https://www.instagram.com/pir0tecniasanrafael20225']],
        ];
        $records[] = ['section' => 'social', 'title' => 'TikTok', 'payload' => ['url' => 'https://www.tiktok.com/@pirosanrafael']];
        foreach (['Bodas', 'XV años', 'Bautizos', 'Graduaciones', 'Cumpleaños', 'Fiestas patronales', 'Eventos religiosos', 'Ferias', 'Eventos gubernamentales', 'Eventos empresariales', 'Conciertos y festividades', 'Eventos deportivos', 'Celebraciones privadas'] as $title) {
            $records[] = ['section' => 'services', 'title' => $title, 'body' => 'Propuestas profesionales preestablecidas y personalizadas. Consulta tu fecha lo antes posible; las condiciones del lugar y la disponibilidad se revisan antes de confirmar.', 'payload' => ['proposal_kind' => 'ambas']];
        }
        foreach (['Municipio de Comala', 'Municipio de Cuauhtémoc'] as $title) {
            $records[] = ['section' => 'collaborators', 'title' => $title, 'body' => 'Colaboración sujeta a autorización documental. No implica aval gubernamental.', 'payload' => []];
        }
        $records[0]['payload']['history'] = $records[0]['payload']['about_body'];

        return $records;
    }
}
