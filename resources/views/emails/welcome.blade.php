<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Welcome to Cricwire</title>
</head>
<body style="margin:0; padding:0; background-color:#0f172a; font-family:Arial, Helvetica, sans-serif; color:#e2e8f0;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color:#0f172a; padding:32px 16px;">
        <tr>
            <td align="center">
                <table width="600" cellpadding="0" cellspacing="0" style="max-width:600px; width:100%; background-color:#1e293b; border-radius:12px; overflow:hidden; border:1px solid #334155;">
                    <tr>
                        <td style="background:linear-gradient(135deg, #0ea5e9, #2563eb); padding:28px 32px; text-align:center;">
                            <h1 style="margin:0; font-size:26px; color:#ffffff; letter-spacing:0.5px;">Welcome to Cricwire! 🏏</h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:32px;">
                            <p style="margin:0 0 16px; font-size:16px; line-height:1.6; color:#f8fafc;">
                                Hi {{ $user->name ?? 'Cricket Fan' }},
                            </p>
                            <p style="margin:0 0 16px; font-size:15px; line-height:1.6; color:#cbd5e1;">
                                Thanks for joining <strong>Cricwire</strong>! Your account is all set up and ready to go.
                            </p>
                            <p style="margin:0 0 24px; font-size:15px; line-height:1.6; color:#cbd5e1;">
                                Follow live cricket scores, build your squads, challenge friends in Squad Battles, and earn CricGems along the way.
                            </p>
                            <table cellpadding="0" cellspacing="0" style="margin:0 auto 24px;">
                                <tr>
                                    <td style="background-color:#0ea5e9; border-radius:8px;">
                                        <a href="{{ $homeUrl }}" style="display:inline-block; padding:12px 28px; font-size:15px; font-weight:bold; color:#ffffff; text-decoration:none;">
                                            Explore Cricwire
                                        </a>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin:0; font-size:13px; line-height:1.5; color:#94a3b8;">
                                If you have any questions, just reply to this email—we're happy to help.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color:#0f172a; padding:16px 32px; text-align:center; font-size:12px; color:#64748b;">
                            &copy; {{ date('Y') }} Cricwire. All rights reserved.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
