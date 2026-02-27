<?php

namespace App\Http\ExternalAPI\CoinGecko;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use App\Models\Token;
use GuzzleHttp;
use Illuminate\Support\Facades\Config;

class CoinGeckoAPI
{
    protected const TAG = "CoinGeckoAPI";

    protected static function getKey() { return Config::get('services.coingecko.key'); }

    protected const ApiEndPoint = 'https://api.coingecko.com/api/v3/';
    
    /**
     * Timerate
     */
    private static function withTimeRate() {
        Cache::get(self::TAG.'_counterActualp', function() {
            if(!Cache::has(self::TAG.'_timerate')) { 
                Log::info(self::TAG.' initialize time rate', array());
            }
            Cache::put(self::TAG.'_timerate', Cache::get(self::TAG.'_counter', 0));
            Cache::put(self::TAG.'_counter', 0);
            Cache::put(self::TAG.'_counterActualp', true, 60);
        });
        $timerate = Cache::get(self::TAG.'_timerate');
        if($timerate >= config('timerate.coingecko_api_max_timerate')) {
            Log::alert(self::TAG.' exceed MAX timerate', ['timerate' => $timerate]);
        }
        if($timerate >= config('timerate.coingecko_api_danger_timerate')) {
            Log::alert(self::TAG.' danger timerate', ['timerate' => $timerate]);
        } else {
            Log::info(self::TAG, ['timerate' => $timerate]);
        }
        Cache::increment(self::TAG.'_counter');
    }

    public static function getActualTimerate() {
        return Cache::get(self::TAG.'_timerate');
    }
   
    public function getCoinGeckoTokenId(Token $token) {
        $coinGeckoId = $token->coin_gecko_id;
        if(!is_null($coinGeckoId) || $coinGeckoId === "") 
            return $coinGeckoId;

        self::withTimeRate();
        $client = new GuzzleHttp\Client([
            'base_uri' => self::ApiEndPoint
        ]);
        $chainId = $token->chain == 'bsc' ? 'binance-smart-chain' : 'arbitrum-one';
        try {
            $response = $client->request('GET', 
                'coins/'.$chainId.'/contract'.'/'.$token->contract_address, [
                'debug' => config('app.debug') && config('app.debugExternalAPIs'),
                'query' => [
                    'x_cg_demo_api_key' => self::getKey()
                ]
            ]);
            if ($response->getStatusCode() != 200) {
                if ($response->getStatusCode() == 404) {
                    $token->coin_gecko_id = ""; // for prevent future requests
                    $token->save();
                }
                Log::warning(self::TAG, [
                    'msg' => 'Something went wrong',
                    'response' => $response
                ]);
                return null;
            } else {
                $responseJson = json_decode($response->getBody());
                $tokenCoinGeckoId = $responseJson->id;
                Log::info('Add new Token ID ' . $tokenCoinGeckoId . ' for symbol ' . $token->symbol);
                $token->coin_gecko_id = $tokenCoinGeckoId;
                $token->save();
                return $tokenCoinGeckoId;
            }
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            if($e->hasResponse()) {
                if ($e->getResponse()->getStatusCode() == 404) { 
                    $token->coin_gecko_id = ""; // for prevent future requests
                    $token->save();
                }
            }
            Log::error(self::TAG, [
                'msg' => 'Something went wrong',
                'error' => $e
            ]);
        }
    }

    public function splitIntoRanges($utcTimestamps) {
        $sorted = collect($utcTimestamps)->sort();
        $actualGroup = []; 
        $groups = [];
        foreach($sorted as $timestamp) {
            $count = count($actualGroup);
            if($count == 0) {
                $actualGroup[] = $timestamp;
            } else {
                if(Carbon::createFromTimestampUTC($timestamp)->diffInMinutes(
                    Carbon::createFromTimestampUTC($actualGroup[0])) 
                        > 24 * 59) {
                    $groups[] = $actualGroup;
                    $actualGroup = [$timestamp];
                } else {
                    $actualGroup[] = $timestamp;
                }
            }
        }
        if(count($actualGroup) > 0) {
            $groups[] = $actualGroup;
        }

        return $groups;
    }

    /***
     * Fetch price
     */
    public function fetchHistoricalPrices(Token $token, $timeRange) {
        self::withTimeRate();
        $tokenCoinGeckoId = $this->getCoinGeckoTokenId($token);
        
        $client = new GuzzleHttp\Client([
            'base_uri' => self::ApiEndPoint,
            'headers' => [
                'Content-Type' => 'application/json'
            ]
        ]);
        $fromTime = Carbon::createFromTimestampUTC($timeRange[0]);
        $to = 
            count($timeRange) == 1 ? $fromTime->addHour()->timestamp
                : $timeRange[count($timeRange) -1];
        if($fromTime->diffInMinutes(Carbon::createFromTimestampUTC($to)) <= 5) {
            $to = $fromTime->addHour()->timestamp;
        }
        $response = $client->request('GET', 
            'coins/'.$tokenCoinGeckoId.'/market_chart/range', [
            'debug' => config('app.debug') && config('app.debugExternalAPIs'),
            'query' => [
                'vs_currency' => 'usd',
                'from' => $timeRange[0],
                'to' => $to,
                'x_cg_demo_api_key' => self::getKey() 
            ]
        ]);                
        if ($response->getStatusCode() != 200) {
            Log::warning(self::TAG, [
                'msg' => 'Something went wrong',
                'response' => $response
            ]);
            return null;
        } else {
            $responseJson = json_decode($response->getBody());
            $prices = collect($responseJson->prices);
            $results = 
                collect($timeRange)
                    ->map(function($timestamp) use ($prices) {
                        $time = Carbon::createFromTimestamp($timestamp);
                        $sorted = $prices->sortBy(
                            function ($responsePrice) use ($time) {
                                $timeResponse = Carbon::createFromTimestampMsUTC($responsePrice[0]);
                                return $time->diffInMinutes($timeResponse);
                            })
                            ->values();
                        $approxResult = $sorted->first();
                        return [$timestamp, $approxResult];
                    });
            return $results;
        }
    } 

    public function fetchPrice(Token ...$tokens)
    {
        self::withTimeRate();
        $tokens = collect($tokens);
        $coinGeckoIds = $tokens
            ->map(fn ($token) => $token->coin_gecko_id)
            ->filter (fn ($id) => $id)
            ->reduce(fn ($acc, $id) => empty($acc) ? $id : ($acc . ',' . $id));
        if(!$coinGeckoIds) {
            return null;
        }

        $client = new GuzzleHttp\Client([
            'base_uri' => self::ApiEndPoint
        ]);
        $response = $client->request('GET', 
            'simple/price', 
            [
                'debug' => config('app.debug') && config('app.debugExternalAPIs'),
                'query' => [
                    'vs_currencies' => 'usd',
                    'include_last_updated_at' => 'true',
                    'ids' => $coinGeckoIds
                ]
            ]);                
        if ($response->getStatusCode() != 200) {
            Log::warning(self::TAG, [
                'msg' => 'Something went wrong',
                'response' => $response
            ]);
            return null;
        } else {
            $responseJson = json_decode($response->getBody());
            $prices = collect($responseJson);
            $results = 
                $prices
                    ->map(function($priceData, $tokenId) {
                        Token::where('coin_gecko_id', $tokenId)
                            ->update(
                            [
                                'usdPrice' => $priceData->usd, 
                                'updated_at' => Carbon::createFromTimestampUTC($priceData->last_updated_at)
                            ]
                        );
                        return $priceData;
                    });
            return $results;
        }
    } 
}