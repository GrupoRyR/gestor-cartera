<?php

// Core settings, merged by CoreServiceProvider under the "core" key:
// read them with config('core.<setting>'). Only this file calls env().
return [

    // Seed defaults for the company parameters of the client statuses. The
    // live values are company parameters that admins edit; read those, not
    // these. grace_days: days after an invoice's due date before it counts
    // as overdue for the status. due_soon_days: days before the due date
    // that make a client "due soon".
    //
    // features: what each company uses of the app (Contracts\Enums\CompanyFeature).
    // soportes: payment supports; advisor_portal: advisors see their own
    // portfolio; comisiones: commissions; advisor_writes_commitments: the
    // client's advisor writes its payment commitments (otherwise the portfolio
    // analyst or manager does). Only a literal true turns a feature on: a
    // missing one, or any other value (1, "true"), is off.
    'companies' => [
        'SGX' => [
            'grace_days' => 15,
            'due_soon_days' => 5,
            'features' => [
                'soportes' => true,
                'advisor_portal' => true,
                'comisiones' => true,
                'advisor_writes_commitments' => true,
            ],
        ],
        'SDC' => [
            'grace_days' => 5,
            'due_soon_days' => 5,
            'features' => [
                'soportes' => false,
                'advisor_portal' => false,
                'comisiones' => false,
                'advisor_writes_commitments' => false,
            ],
        ],
    ],

    // Only e-mails of these domains are matched with SAP advisors at sign-in,
    // and so only they can get the "asesor" role on their own (audit S-17).
    // The domain must be exactly one of these: no subdomains.
    'auth' => [
        'company_domains' => ['segurex.com', 'derivadoscol.com'],
    ],

    // Who receives the alert of core:verificar-auditoria when the hash chain
    // of the audit trail is broken, and the notice of an "asesor" role given
    // at sign-in (IT and internal control), from a comma-separated list.
    'audit' => [
        'alert_recipients' => array_values(array_filter(
            array_map(trim(...), explode(',', (string) env('CORE_AUDIT_ALERT_RECIPIENTS', ''))),
            fn (string $recipient): bool => $recipient !== '',
        )),
    ],

];
