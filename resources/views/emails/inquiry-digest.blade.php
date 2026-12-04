<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:32px 12px;background-color:#edf2f7;">
    @php
        $font = 'font-family:Helvetica,Arial,sans-serif;';
        $sectionTitle = 'font-size:13px;'.$font.'font-weight:700;color:#667085;text-transform:uppercase;letter-spacing:0.08em;display:block;margin-bottom:12px;';
        $sectionPad = 'padding:24px 32px 0;';
        $totals = $report['totals'];
        // A secretary: "the agents under Cagayan". A team leader: the team's name, "Team Alpha".
        $whose = $role === \App\Services\Reports\InquiryDigestService::SECRETARY ? 'the '.lcfirst($scope) : $scope;
        $stateColor = ['answered' => '#067647', 'unanswered' => '#b42318', 'pending' => '#b54708', 'closed' => '#667085'];
        $tiles = [
            ['Inquiries', $totals['all'], '#162033'],
            ['Answered', $totals['answered'], '#067647'],
            ['Not answered yet', $totals['unanswered'], '#b42318'],
            ['Waiting for approval', $totals['pending'], '#b54708'],
        ];
    @endphp
    <center>
        <table align="center" border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;width:100%;margin:0;padding:0;">
            <tbody>
                <tr>
                    <td align="center" valign="top" style="margin:0;padding:0;">
                        <table border="0" cellpadding="0" cellspacing="0" width="100%"
                            style="border-collapse:collapse;width:100%;max-width:640px;background-color:#ffffff;border-radius:24px;overflow:hidden;box-shadow:0 18px 48px rgba(15, 23, 42, 0.12);">
                            <tbody>

                                <tr>
                                    <td align="center" valign="top" style="background:#245ee0;padding:40px 24px 32px;border-bottom:1px solid #1f478b;">
                                        <img align="center" alt="Filipino Homes" src="https://api2.filipinohomes.com/fh-logo-white.png" width="320"
                                            style="max-width:320px;width:100%;display:inline !important;border:0;height:auto;" />
                                    </td>
                                </tr>

                                <tr>
                                    <td align="center" valign="top" style="background-color:#f5f8ff;padding:24px 24px 20px;border-bottom:1px solid #d6e2fb;">
                                        <span style="font-size:24px;line-height:32px;{{ $font }}font-weight:700;color:#162033;display:block;">
                                            Listing Inquiries
                                        </span>
                                        <span style="font-size:14px;{{ $font }}color:#475467;display:block;margin-top:6px;">
                                            {{ $scope }} · {{ $dateLabel }}
                                        </span>
                                    </td>
                                </tr>

                                <tr>
                                    <td align="left" valign="top" style="{{ $sectionPad }}">
                                        <span style="font-size:15px;line-height:26px;{{ $font }}color:#475467;display:block;">
                                            Hello {{ $recipientName }}, here are the listing inquiries of {{ $whose }} on {{ $dateLabel }}.
                                        </span>
                                    </td>
                                </tr>

                                <tr>
                                    <td align="left" valign="top" style="{{ $sectionPad }}">
                                        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;">
                                            <tbody>
                                                <tr>
                                                    @foreach ($tiles as [$label, $value, $color])
                                                        <td align="center" valign="top" width="25%" style="padding:14px 6px;background:#f8fafc;border:1px solid #d6dee8;">
                                                            <span style="font-size:24px;line-height:30px;{{ $font }}font-weight:700;color:{{ $color }};display:block;">{{ number_format($value) }}</span>
                                                            <span style="font-size:12px;line-height:16px;{{ $font }}color:#667085;display:block;margin-top:4px;">{{ $label }}</span>
                                                        </td>
                                                    @endforeach
                                                </tr>
                                            </tbody>
                                        </table>
                                    </td>
                                </tr>

                                @foreach ($report['agents'] as $agent)
                                    @continue(count($agent['rows']) === 0)
                                    <tr>
                                        <td align="left" valign="top" style="{{ $sectionPad }}">
                                            <span style="{{ $sectionTitle }}">
                                                {{ $agent['name'] }} · {{ $agent['count'] }} {{ $agent['count'] === 1 ? 'inquiry' : 'inquiries' }}@if ($agent['unanswered'] > 0), {{ $agent['unanswered'] }} not answered yet @endif
                                            </span>
                                            <table border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;border:1px solid #d6dee8;">
                                                <tbody>
                                                    @foreach ($agent['rows'] as $row)
                                                        <tr>
                                                            <td align="left" valign="top" style="padding:10px 14px;background:#f8fafc;border-bottom:1px solid #e7edf3;">
                                                                <span style="font-size:14px;line-height:20px;{{ $font }}color:#162033;display:block;">
                                                                    <strong>{{ $row['client'] }}</strong>
                                                                    <span style="color:#98a2b3;">· {{ $row['time'] }}</span>
                                                                </span>
                                                                <span style="font-size:13px;line-height:20px;{{ $font }}color:#475467;display:block;">
                                                                    @if ($row['link'])
                                                                        <a href="{{ $row['link'] }}" style="color:#245ee0;text-decoration:none;">{{ $row['listing'] }}</a>
                                                                    @else
                                                                        {{ $row['listing'] }}
                                                                    @endif
                                                                    @if ($row['code'])
                                                                        <span style="color:#98a2b3;">· {{ $row['code'] }}</span>
                                                                    @endif
                                                                </span>
                                                            </td>
                                                            <td align="right" valign="top" width="130" style="padding:10px 14px;background:#f8fafc;border-bottom:1px solid #e7edf3;">
                                                                <span style="font-size:12px;line-height:20px;{{ $font }}font-weight:700;color:{{ $stateColor[$row['state']] ?? '#667085' }};display:block;">
                                                                    {{ $row['state_label'] }}
                                                                </span>
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </td>
                                    </tr>
                                @endforeach

                                @if ($report['not_listed'] > 0 || $totals['rejected'] > 0 || $totals['closed'] > 0)
                                    <tr>
                                        <td align="left" valign="top" style="{{ $sectionPad }}">
                                            <span style="font-size:13px;line-height:20px;{{ $font }}color:#667085;display:block;">
                                                @if ($report['not_listed'] > 0)
                                                    {{ number_format($report['not_listed']) }} more {{ $report['not_listed'] === 1 ? 'inquiry is' : 'inquiries are' }} counted above and not listed here.
                                                @endif
                                                @if ($totals['closed'] > 0)
                                                    {{ number_format($totals['closed']) }} {{ $totals['closed'] === 1 ? 'was' : 'were' }} closed without a reply.
                                                @endif
                                                @if ($totals['rejected'] > 0)
                                                    {{ number_format($totals['rejected']) }} rejected {{ $totals['rejected'] === 1 ? 'inquiry is' : 'inquiries are' }} not counted or listed.
                                                @endif
                                            </span>
                                        </td>
                                    </tr>
                                @endif

                                @if ($inboxUrl)
                                    <tr>
                                        <td align="center" valign="top" style="padding:28px 32px 0;">
                                            <a href="{{ $inboxUrl }}"
                                                style="display:inline-block;background:#245ee0;color:#ffffff;font-size:15px;{{ $font }}font-weight:700;text-decoration:none;padding:12px 28px;border-radius:10px;">
                                                Open Listing Inquiries
                                            </a>
                                        </td>
                                    </tr>
                                @endif

                                <tr>
                                    <td align="center" valign="top" style="padding:28px 32px 32px;">
                                        <span style="font-size:12px;line-height:20px;{{ $font }}color:#98a2b3;display:block;border-top:1px solid #e7edf3;padding-top:20px;">
                                            Generated automatically by filipinohomes.com. "Answered" is as of the time this was sent.
                                            Clients' contact details and messages are on the website, not in this email.
                                        </span>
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
