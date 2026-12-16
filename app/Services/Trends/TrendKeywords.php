<?php

namespace App\Services\Trends;

/** Startowa lista fraz z branży dom i wnętrza (można ją zmienić w panelu, zakładka Trendy → Ustawienia). */
final class TrendKeywords
{
    public const DEFAULT = [
        // salon
        'stolik kawowy', 'szafka rtv', 'komoda', 'regał', 'sofa', 'narożnik', 'fotel', 'pufa', 'witryna', 'półka ścienna',
        'lustro', 'dywan', 'lampa podłogowa', 'zasłony', 'stolik ratanowy',
        // sypialnia
        'łóżko', 'rama łóżka', 'stelaż łóżka', 'materac', 'szafka nocna', 'szafa', 'toaletka', 'łóżko kontynentalne',
        'zagłówek', 'pościel',
        // jadalnia i kuchnia
        'stół do jadalni', 'krzesła do jadalni', 'hoker', 'wózek kuchenny', 'barek', 'kredens', 'stół rozkładany',
        // łazienka
        'szafka łazienkowa', 'szafka pod umywalkę', 'słupek łazienkowy', 'lustro łazienkowe', 'regał łazienkowy',
        // przedpokój i przechowywanie
        'szafka na buty', 'wieszak stojący', 'garderoba', 'organizer', 'kosz na pranie', 'pudełka do przechowywania',
        // biuro
        'biurko', 'krzesło biurowe', 'fotel gamingowy', 'biurko regulowane', 'regał na książki',
        // dzieci
        'łóżko dziecięce', 'biurko dziecięce', 'domek dla dzieci', 'piaskownica',
        // ogród i balkon
        'meble ogrodowe', 'meble balkonowe', 'leżak', 'huśtawka ogrodowa', 'pawilon ogrodowy', 'parasol ogrodowy',
        'markiza', 'szklarnia', 'domek narzędziowy', 'kompostownik', 'donica', 'grill', 'palenisko ogrodowe',
        'ławka ogrodowa', 'hamak', 'basen ogrodowy', 'pergola', 'ogrodzenie', 'gabion', 'skrzynia ogrodowa',
        // zwierzęta
        'drapak dla kota', 'kojec dla psa', 'buda dla psa', 'klatka dla królika', 'legowisko dla psa',
        // sport i rekreacja
        'rowerek stacjonarny', 'bieżnia', 'hantle', 'ławka do ćwiczeń', 'trampolina',
        // sezonowe
        'choinka sztuczna', 'dekoracje świąteczne', 'lampki choinkowe', 'kominek elektryczny', 'grzejnik olejowy',
        'wentylator', 'klimatyzer', 'osłona przeciwsłoneczna',
        // styl
        'meble loft', 'meble skandynawskie', 'meble boho', 'meble z drewna tekowego', 'meble z palet',
    ];
}
