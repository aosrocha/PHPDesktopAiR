<?php
declare(strict_types=1);

final class CalculatorRates
{
    private const CURRENCIES = ['BRL', 'USD', 'EUR', 'GBP', 'JPY', 'CAD', 'AUD', 'CHF', 'ARS', 'CLP', 'MXN'];

    public static function quote(string $from, string $to): array
    {
        if (!in_array($from, self::CURRENCIES, true) || !in_array($to, self::CURRENCIES, true)) {
            throw new FileManagerException('Selecione moedas válidas.', 400);
        }
        if ($from === $to) return ['rate'=>1, 'timestamp'=>null];
        if (!function_exists('curl_init')) throw new FileManagerException('Habilite cURL no PHP para consultar cotações.', 503);
        $currencies = array_values(array_diff([$from,$to], ['BRL']));
        $rates = self::fetch($currencies);
        return ['rate'=>$rates[$from]['value']/$rates[$to]['value'],
            'timestamp'=>min(array_column(array_intersect_key($rates,array_flip($currencies)), 'timestamp'))];
    }

    private static function fetch(array $currencies): array
    {
        $pairs = array_map(static fn(string $code): string => $code.'-BRL', $currencies);
        $request = curl_init('https://economia.awesomeapi.com.br/json/last/'.implode(',', $pairs));
        curl_setopt_array($request, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>12]);
        $body = curl_exec($request);
        $status = curl_getinfo($request,CURLINFO_RESPONSE_CODE);
        $data = is_string($body) && $status === 200 ? json_decode($body,true) : null;
        $rates = ['BRL'=>['value'=>1,'timestamp'=>null]];
        foreach ($currencies as $code) {
            $row = $data[$code.'BRL'] ?? [];
            $rate = is_numeric($row['bid'] ?? null) ? (float)$row['bid'] : 0;
            $timestamp = filter_var($row['timestamp'] ?? null, FILTER_VALIDATE_INT);
            if ($rate <= 0 || !is_finite($rate) || !$timestamp) {
                throw new FileManagerException('Cotação indisponível na AwesomeAPI. Tente novamente em instantes.', 502);
            }
            $rates[$code] = ['value'=>$rate,'timestamp'=>$timestamp];
        }
        return $rates;
    }
}
