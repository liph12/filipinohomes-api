<?php

namespace App\Services\Inquiry;

use App\Support\LeadChannel;
use Illuminate\Support\Facades\DB;

/**
 * Inquiry Analytics: "where the inquiry came from" by marketing channel (Google, Facebook, ChatGPT, direct…), from the
 * channel saved on each inquiry (chats.lead_channel). Same scope and filters as every Inquiry Analytics tab.
 *
 * Each row counts inquiries by the channel that brought the client to THIS inquiry (the last outside arrival) and, beside
 * it, how many of the scope's inquiries started with that channel (the first arrival). Inquiries with no channel recorded
 * (everything before the column existed, and inquiries sent by an old cached copy of the website) form one "not recorded"
 * bucket that is shown but never ranked.
 *
 * A host that has not run the migration answers with an empty report and meta.ready = false, never an error.
 */
class InquiryChannelService extends InquiryInsightsService
{
    public function channels(): array
    {
        if (! LeadChannel::ready()) {
            return [
                'data' => [],
                'totals' => ['inquiry_count' => 0, 'recorded' => 0, 'not_recorded' => 0],
                'meta' => ['ready' => false, 'date_from' => $this->dateFrom, 'date_to' => $this->dateTo],
            ];
        }

        $last = $this->baseInquiryQuery()
            ->groupBy('chats.lead_channel')
            ->get([
                DB::raw('chats.lead_channel as channel'),
                DB::raw('COUNT(*) as inquiry_count'),
                DB::raw('COUNT(DISTINCT chats.user_id) as unique_clients'),
            ]);

        $first = $this->baseInquiryQuery()
            ->whereNotNull('chats.lead_first_channel')
            ->groupBy('chats.lead_first_channel')
            ->get([DB::raw('chats.lead_first_channel as channel'), DB::raw('COUNT(*) as c')])
            ->pluck('c', 'channel');

        $rows = [];
        $notRecorded = ['key' => 'unknown', 'name' => 'Not recorded', 'inquiry_count' => 0, 'unique_clients' => 0, 'first_touch_count' => 0];

        foreach ($last as $r) {
            if ($r->channel === null || $r->channel === '') {
                $notRecorded['inquiry_count'] = (int) $r->inquiry_count;
                $notRecorded['unique_clients'] = (int) $r->unique_clients;

                continue;
            }

            $rows[(string) $r->channel] = [
                'key' => (string) $r->channel,
                'name' => LeadChannel::label((string) $r->channel),
                'inquiry_count' => (int) $r->inquiry_count,
                'unique_clients' => (int) $r->unique_clients,
                'first_touch_count' => (int) ($first[(string) $r->channel] ?? 0),
            ];
        }

        // A channel that started inquiries but brought none of the last arrivals still belongs in the table.
        foreach ($first as $channel => $count) {
            $rows[(string) $channel] ??= [
                'key' => (string) $channel,
                'name' => LeadChannel::label((string) $channel),
                'inquiry_count' => 0,
                'unique_clients' => 0,
                'first_touch_count' => (int) $count,
            ];
        }

        $data = array_values($rows);
        usort($data, fn ($a, $b) => [$b['inquiry_count'], $b['first_touch_count']] <=> [$a['inquiry_count'], $a['first_touch_count']]);

        $recorded = array_sum(array_column($data, 'inquiry_count'));

        if ($notRecorded['inquiry_count'] > 0) {
            $data[] = $notRecorded;
        }

        return [
            'data' => $data,
            'totals' => [
                'inquiry_count' => $recorded + $notRecorded['inquiry_count'],
                'recorded' => $recorded,
                'not_recorded' => $notRecorded['inquiry_count'],
            ],
            'meta' => ['ready' => true, 'date_from' => $this->dateFrom, 'date_to' => $this->dateTo],
        ];
    }
}
