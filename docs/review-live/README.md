# Live Chrome policy-function review (Opus-brain directed)
Orchestrator (Opus 4.8) drives Chrome; Opus brain agents analyze live captures + direct probes.
Captures land here per function. Target: http://localhost:5173/insurehub (admin@insurehub.co.th)
Functions: create (/policies/new), edit (/policies/:id/edit-draft), add payments (PolicyPaymentModal),
endorsement (PolicyEndorsementModal), renew (/policies/:id/renewal + /policies/new?renewFrom).

NOTE: dev server may be serving a PRE-PR#107 build (เลขที่ใบสมัคร hint still in value, not placeholder).
