<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:32px 12px;background-color:#edf2f7;">
    @php
        $font = 'font-family:Helvetica,Arial,sans-serif;';
        $sectionTitle = 'font-size:13px;'.$font.'font-weight:700;color:#667085;text-transform:uppercase;letter-spacing:0.08em;display:block;margin-bottom:10px;';
        $th = 'font-size:12px;'.$font.'font-weight:700;color:#667085;text-transform:uppercase;letter-spacing:0.05em;padding:8px 8px;border-bottom:1px solid #d6dee8;text-align:left;';
        $td = 'font-size:14px;'.$font.'color:#344054;padding:8px 8px;border-bottom:1px solid #e7edf3;vertical-align:top;';
        $t = $brief['inquiries']['totals'] ?? null;
    @endphp
    <center>
        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;width:100%;max-width:640px;background-color:#ffffff;border-radius:24px;overflow:hidden;">
            <tbody>
                <tr>
                    <td align="center" style="background:#245ee0;padding:32px 24px 24px;">
                        <img alt="Filipino Homes" src="https://api2.filipinohomes.com/fh-logo-white.png" width="280" style="max-width:280px;width:100%;display:inline !important;border:0;height:auto;" />
                    </td>
                </tr>
                <tr>
                    <td align="center" style="background-color:#f0f5ff;padding:22px 24px 18px;border-bottom:1px solid #d3e0fb;">
                        <span style="font-size:22px;line-height:30px;{{ $font }}font-weight:700;color:#1d4fc4;display:block;">Morning brief</span>
                        <span style="font-size:14px;{{ $font }}color:#475467;display:block;margin-top:6px;">Good morning, {{ $recipientName }}</span>
                    </td>
                </tr>

                @if ($brief['all_clear'])
                <tr>
                    <td align="left" style="padding:24px 28px 0;">
                        <span style="font-size:15px;line-height:24px;{{ $font }}color:#15803d;display:block;font-weight:700;">All clear: nothing is waiting for you and everything is running.</span>
                    </td>
                </tr>
                @endif

                @if (count($brief['could_not_read']) > 0)
                <tr>
                    <td align="left" style="padding:24px 28px 0;">
                        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                            <tr>
                                <td style="padding:12px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;">
                                    <span style="font-size:14px;{{ $font }}font-weight:700;color:#b45309;display:block;">Could not be read just now</span>
                                    <span style="font-size:13px;line-height:20px;{{ $font }}color:#475467;display:block;margin-top:4px;">{{ implode(', ', $brief['could_not_read']) }}. Their counts are missing from this email, which does not mean they are zero.</span>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
                @endif

                @if (count($brief['problems']) > 0)
                <tr>
                    <td align="left" style="padding:24px 28px 0;">
                        <span style="{{ $sectionTitle }}">Not running as it should</span>
                        @foreach ($brief['problems'] as $problem)
                            <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-bottom:10px;">
                                <tr>
                                    <td style="padding:12px 14px;background:{{ $problem['level'] === 'urgent' ? '#fef2f2' : '#fffbeb' }};border:1px solid {{ $problem['level'] === 'urgent' ? '#fecaca' : '#fde68a' }};border-radius:10px;">
                                        <span style="font-size:14px;{{ $font }}font-weight:700;color:{{ $problem['level'] === 'urgent' ? '#b91c1c' : '#b45309' }};display:block;">{{ $problem['title'] }}</span>
                                        <span style="font-size:13px;line-height:20px;{{ $font }}color:#475467;display:block;margin-top:4px;">{{ $problem['detail'] }}</span>
                                    </td>
                                </tr>
                            </table>
                        @endforeach
                    </td>
                </tr>
                @endif

                @if (count($brief['waiting']) > 0)
                <tr>
                    <td align="left" style="padding:24px 28px 0;">
                        <span style="{{ $sectionTitle }}">Waiting for you</span>
                        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                            @foreach ($brief['waiting'] as $item)
                            <tr>
                                <td style="{{ $td }}"><a href="{{ $item['link'] }}" style="color:#1d4fc4;text-decoration:none;">{{ $item['title'] }}</a></td>
                                <td style="{{ $td }}text-align:right;font-weight:700;white-space:nowrap;">{{ number_format($item['count']) }}</td>
                            </tr>
                            @endforeach
                        </table>
                    </td>
                </tr>
                @endif

                <tr>
                    <td align="left" style="padding:24px 28px 0;">
                        <span style="{{ $sectionTitle }}">Yesterday's inquiries — {{ $brief['date_label'] }}</span>
                        @if ($t === null)
                            <span style="font-size:14px;{{ $font }}color:#b45309;display:block;">Yesterday's inquiries could not be read just now.</span>
                        @elseif ($t['received'] === 0)
                            <span style="font-size:14px;{{ $font }}color:#667085;display:block;">No listing inquiries came in yesterday.</span>
                        @else
                            <span style="font-size:14px;line-height:22px;{{ $font }}color:#344054;display:block;margin-bottom:10px;">
                                <strong>{{ number_format($t['received']) }}</strong> new · <strong style="color:#15803d;">{{ number_format($t['answered']) }}</strong> answered · <strong style="color:#b91c1c;">{{ number_format($t['not_answered']) }}</strong> not answered yet · <strong style="color:#b45309;">{{ number_format($t['pending_approval']) }}</strong> waiting for approval
                            </span>
                            <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
                                <tr>
                                    <th style="{{ $th }}">Office region</th>
                                    <th style="{{ $th }}text-align:right;">New</th>
                                    <th style="{{ $th }}text-align:right;">Answered</th>
                                    <th style="{{ $th }}text-align:right;">Not yet</th>
                                </tr>
                                @foreach ($brief['inquiries']['regions'] as $region)
                                <tr>
                                    <td style="{{ $td }}">{{ $region['label'] }}</td>
                                    <td style="{{ $td }}text-align:right;">{{ $region['totals']['received'] }}</td>
                                    <td style="{{ $td }}text-align:right;color:#15803d;">{{ $region['totals']['answered'] }}</td>
                                    <td style="{{ $td }}text-align:right;{{ $region['totals']['not_answered'] > 0 ? 'color:#b91c1c;font-weight:700;' : '' }}">{{ $region['totals']['not_answered'] }}</td>
                                </tr>
                                @endforeach
                            </table>
                        @endif
                    </td>
                </tr>

                <tr>
                    <td align="left" style="padding:24px 28px 28px;">
                        <span style="font-size:12px;line-height:18px;{{ $font }}color:#98a2b3;display:block;">Sent automatically every morning to the admins. Yesterday's inquiries count every conversation started that day, Assume Balance included, so they can be higher than the AI Report's. You can turn it off in System Settings.</span>
                    </td>
                </tr>
            </tbody>
        </table>
    </center>
</body>
</html>
