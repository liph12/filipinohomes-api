<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:32px 12px;background-color:#edf2f7;">
    @php
        $t = $region['totals'];
        $font = 'font-family:Helvetica,Arial,sans-serif;';
        $sectionTitle = 'font-size:13px;'.$font.'font-weight:700;color:#667085;text-transform:uppercase;letter-spacing:0.08em;display:block;margin-bottom:10px;';
        $th = 'font-size:12px;'.$font.'font-weight:700;color:#667085;text-transform:uppercase;letter-spacing:0.05em;padding:8px 8px;border-bottom:1px solid #d6dee8;text-align:left;';
        $td = 'font-size:14px;'.$font.'color:#344054;padding:8px 8px;border-bottom:1px solid #e7edf3;vertical-align:top;';
        $card = 'padding:14px 6px;background:#f8fafc;border:1px solid #d6dee8;text-align:center;';
        $statNum = 'font-size:24px;line-height:30px;'.$font.'font-weight:800;color:#162033;display:block;';
        $statLbl = 'font-size:12px;'.$font.'color:#667085;display:block;margin-top:4px;';
        $stateColor = ['pending_approval' => '#b45309', 'rejected' => '#667085', 'answered' => '#15803d', 'not_answered' => '#b91c1c', 'closed' => '#667085'];
        $isTeam = ($region['kind'] ?? 'region') === 'team';
    @endphp
    <center>
        <table align="center" border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;width:100%;margin:0;padding:0;">
            <tbody>
                <tr>
                    <td align="center" valign="top" style="margin:0;padding:0;">
                        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;width:100%;max-width:640px;background-color:#ffffff;border-radius:24px;overflow:hidden;">
                            <tbody>
                                <tr>
                                    <td align="center" valign="top" style="background:#245ee0;padding:32px 24px 24px;">
                                        <img align="center" alt="Filipino Homes" src="https://api2.filipinohomes.com/fh-logo-white.png" width="280" style="max-width:280px;width:100%;display:inline !important;border:0;height:auto;" />
                                    </td>
                                </tr>
                                <tr>
                                    <td align="center" valign="top" style="background-color:#f0f5ff;padding:22px 24px 18px;border-bottom:1px solid #d3e0fb;">
                                        <span style="font-size:22px;line-height:30px;{{ $font }}font-weight:700;color:#1d4fc4;display:block;">{{ $isTeam ? 'Your team' : $region['label'] }} — inquiries</span>
                                        <span style="font-size:14px;{{ $font }}color:#475467;display:block;margin-top:6px;">{{ $dateLabel }}</span>
                                    </td>
                                </tr>

                                {{-- Totals: two rows of three, so nothing squeezes on a phone --}}
                                <tr>
                                    <td align="left" valign="top" style="padding:22px 24px 0;">
                                        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                                            <tr>
                                                <td width="33%" style="{{ $card }}"><span style="{{ $statNum }}">{{ number_format($t['received']) }}</span><span style="{{ $statLbl }}">New inquiries</span></td>
                                                <td width="33%" style="{{ $card }}"><span style="{{ $statNum }}color:#15803d;">{{ number_format($t['answered']) }}</span><span style="{{ $statLbl }}">Answered</span></td>
                                                <td width="33%" style="{{ $card }}"><span style="{{ $statNum }}color:#b91c1c;">{{ number_format($t['not_answered']) }}</span><span style="{{ $statLbl }}">Not answered yet</span></td>
                                            </tr>
                                            <tr>
                                                <td width="33%" style="{{ $card }}"><span style="{{ $statNum }}color:#b45309;">{{ number_format($t['pending_approval']) }}</span><span style="{{ $statLbl }}">Waiting for approval</span></td>
                                                <td width="33%" style="{{ $card }}"><span style="{{ $statNum }}">{{ number_format($t['reached_agent']) }}</span><span style="{{ $statLbl }}">Reached an agent</span></td>
                                                <td width="33%" style="{{ $card }}"><span style="{{ $statNum }}color:#667085;">{{ number_format($t['rejected']) }}</span><span style="{{ $statLbl }}">Not approved</span></td>
                                            </tr>
                                        </table>
                                        <span style="font-size:12px;{{ $font }}color:#98a2b3;display:block;margin-top:8px;">"Answered" means an agent, team leader or admin wrote back in Filipino Homes chat. Calls, texts and WhatsApp are not seen, and the automatic assistant's reply does not count.@if ($t['closed'] > 0) {{ $t['closed'] }} {{ $t['closed'] === 1 ? 'inquiry was' : 'inquiries were' }} closed without an answer.@endif</span>
                                    </td>
                                </tr>

                                {{-- By agent --}}
                                @if (count($region['agents']) > 0)
                                <tr>
                                    <td align="left" valign="top" style="padding:24px 24px 0;">
                                        <span style="{{ $sectionTitle }}">By agent</span>
                                        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                                            <tr>
                                                <th style="{{ $th }}">Agent</th>
                                                <th style="{{ $th }}text-align:right;">New</th>
                                                <th style="{{ $th }}text-align:right;">Answered</th>
                                                <th style="{{ $th }}text-align:right;">Not yet</th>
                                            </tr>
                                            @foreach ($region['agents'] as $agent)
                                            <tr>
                                                <td style="{{ $td }}">{{ $agent['name'] }}</td>
                                                <td style="{{ $td }}text-align:right;">{{ $agent['received'] }}</td>
                                                <td style="{{ $td }}text-align:right;color:#15803d;">{{ $agent['answered'] }}</td>
                                                <td style="{{ $td }}text-align:right;{{ $agent['not_answered'] > 0 ? 'color:#b91c1c;font-weight:700;' : '' }}">{{ $agent['not_answered'] }}</td>
                                            </tr>
                                            @endforeach
                                        </table>
                                        @if ($region['agents_more'] > 0)
                                            <span style="font-size:12px;{{ $font }}color:#98a2b3;display:block;margin-top:8px;">and {{ $region['agents_more'] }} more agent{{ $region['agents_more'] === 1 ? '' : 's' }}</span>
                                        @endif
                                    </td>
                                </tr>
                                @endif

                                {{-- Most inquired listings --}}
                                @if (count($region['top_listings']) > 0)
                                <tr>
                                    <td align="left" valign="top" style="padding:24px 24px 0;">
                                        <span style="{{ $sectionTitle }}">Most inquired listings</span>
                                        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                                            @foreach ($region['top_listings'] as $listing)
                                            <tr>
                                                <td style="{{ $td }}">
                                                    @if ($listing['url'])
                                                        <a href="{{ $listing['url'] }}" style="color:#1d4fc4;text-decoration:none;">{{ $listing['name'] }}</a>
                                                    @else
                                                        {{ $listing['name'] }}
                                                    @endif
                                                    @if ($listing['code'])<span style="color:#98a2b3;"> · {{ $listing['code'] }}</span>@endif
                                                </td>
                                                <td style="{{ $td }}text-align:right;white-space:nowrap;">{{ $listing['inquiries'] }} {{ $listing['inquiries'] === 1 ? 'inquiry' : 'inquiries' }}</td>
                                            </tr>
                                            @endforeach
                                        </table>
                                    </td>
                                </tr>
                                @endif

                                {{-- Each inquiry --}}
                                <tr>
                                    <td align="left" valign="top" style="padding:24px 24px 0;">
                                        <span style="{{ $sectionTitle }}">Each inquiry — those that need someone first</span>
                                        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                                            <tr>
                                                <th style="{{ $th }}">Time</th>
                                                <th style="{{ $th }}">Client and listing</th>
                                                <th style="{{ $th }}">Agent</th>
                                                <th style="{{ $th }}">State</th>
                                            </tr>
                                            @foreach ($region['inquiries'] as $inquiry)
                                            <tr>
                                                <td style="{{ $td }}white-space:nowrap;">{{ $inquiry['time'] }}</td>
                                                <td style="{{ $td }}"><strong>{{ $inquiry['client'] }}</strong><br><span style="color:#667085;">{{ $inquiry['listing'] }}</span></td>
                                                <td style="{{ $td }}">{{ $inquiry['agent'] }}</td>
                                                <td style="{{ $td }}color:{{ $stateColor[$inquiry['state']] ?? '#344054' }};font-weight:700;">{{ $inquiry['state_label'] }}</td>
                                            </tr>
                                            @endforeach
                                        </table>
                                        @if ($region['inquiries_more'] > 0)
                                            <span style="font-size:12px;{{ $font }}color:#98a2b3;display:block;margin-top:8px;">and {{ $region['inquiries_more'] }} more inquir{{ $region['inquiries_more'] === 1 ? 'y' : 'ies' }} not listed here</span>
                                        @endif
                                    </td>
                                </tr>

                                <tr>
                                    <td align="left" valign="top" style="padding:24px 24px 28px;">
                                        <span style="font-size:12px;line-height:18px;{{ $font }}color:#98a2b3;display:block;">Sent automatically each morning with the previous day's inquiries @if ($isTeam)to the listings of the agents in {{ $region['label'] }}.@else to listings of {{ $region['label'] }} agents. The region is the listing agent's office region.@endif Every inquiry started that day is counted, including Assume Balance (pasalo), so the numbers can be higher than the AI Report's. A client is named as on their account; their phone number and email address are not included.</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </td>
                </tr>
            </tbody>
        </table>
    </center>
</body>
</html>
