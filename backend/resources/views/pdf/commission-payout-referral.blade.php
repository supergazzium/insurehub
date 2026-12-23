<!doctype html>
<html>
<head>
  <meta charset="utf-8" />
  <title>ค่าแนะนำ / ค่าตำแหน่ง — {{ $agent['code'] }}</title>
  <style>
    @font-face { font-family: 'THSarabunNew'; font-style: normal; font-weight: 400; src: url("{{ storage_path('fonts/THSarabunNew.ttf') }}") format('truetype'); }
    @font-face { font-family: 'THSarabunNew'; font-style: normal; font-weight: 700; src: url("{{ storage_path('fonts/THSarabunNew-Bold.ttf') }}") format('truetype'); }
    * { font-family: 'THSarabunNew', 'Sarabun', DejaVu Sans, sans-serif; box-sizing: border-box; }
    @page { margin: 18px 20px; }
    body { font-size: 11px; color: #1a1a1a; margin: 0; }

    /* ── Header ───────────────────────────────────────────────── */
    .head { display: table; width: 100%; margin-bottom: 6px; }
    .head-l { display: table-cell; width: 26%; vertical-align: middle; }
    .head-l img { height: 42px; }
    .head-c { display: table-cell; width: 48%; vertical-align: middle; text-align: center; }
    .head-c .company { font-size: 15px; font-weight: 700; }
    .head-c .subtitle { font-size: 10px; margin-top: 2px; }
    .head-r { display: table-cell; width: 26%; vertical-align: middle; text-align: right; }
    .head-r .qr { display: inline-block; width: 60px; height: 60px; }
    .head-r .qr img { width: 60px; height: 60px; display: block; }
    .head-r .ask { color: #d9480f; font-size: 8px; margin-top: 3px; }

    /* ── Agent identity box ───────────────────────────────────── */
    .agent-box { border: 1px solid #c8ced6; background: #fbe9d0; display: inline-block; padding: 6px 10px; margin: 4px 0 8px; font-size: 9px; line-height: 1.5; }
    .agent-box b { display: inline-block; min-width: 76px; font-weight: 400; }
    .agent-box .v { font-weight: 700; }

    .greeting { font-size: 9px; margin: 6px 0 8px; }

    /* ── Main table ───────────────────────────────────────────── */
    table.data { width: 100%; border-collapse: collapse; }
    table.data th, table.data td { border: 1px solid #8a95a5; padding: 3px 4px; font-size: 8px; vertical-align: middle; }
    table.data thead th { background: #9db0c8; color: #14213d; font-weight: 700; text-align: center; }
    table.data td.num { text-align: right; }
    table.data td.c { text-align: center; }
    table.data td.red { color: #c92a2a; }
    table.data tfoot td { font-weight: 700; background: #eef2f7; }

    /* ── Summary block ────────────────────────────────────────── */
    .summary { width: 62%; margin-top: 12px; margin-left: auto; margin-right: 0; }
    .summary table { width: 100%; border-collapse: collapse; }
    .summary td { padding: 3px 8px; font-size: 9px; }
    .summary td.lbl { text-align: left; }
    .summary td.base { text-align: right; width: 24%; color: #555; }
    .summary td.tax { text-align: right; width: 20%; }
    .summary tr.hl td { background: #fff200; font-weight: 700; }

    /* ── Signatures ───────────────────────────────────────────── */
    .sign { display: table; width: 100%; margin-top: 34px; }
    .sign-cell { display: table-cell; width: 33.33%; text-align: center; font-size: 9px; }
    .sign-line { margin: 26px 18px 3px; border-top: 1px solid #333; }
    .conf { text-align: center; font-size: 8px; color: #444; margin-top: 14px; }
  </style>
</head>
@php
  $money = fn ($n) => number_format((float) $n, 2);
  $DASH = '—';
  $moneyDash = fn ($n) => ((float) $n) == 0.0 ? $DASH : number_format((float) $n, 2);
  $pct = fn ($n) => $n === null ? $DASH : rtrim(rtrim(number_format((float) $n, 2), '0'), '.') . '%';
  // VAT variant drives the title suffix + whether VAT column/line show.
  $isVatEx = $vatType === '2';   // VAT-EX (VAT added on top)
  $isVatIn = $vatType === '3';   // VAT-IN (VAT inside the amount)
  $showVat = $isVatEx || $isVatIn;
  $variantLabel = $isVatIn ? 'VAT-IN' : ($isVatEx ? 'VAT-EX' : 'Non VAT');
  $periodDisplay = (function ($label) {
      $label = (string) ($label ?? '');
      return preg_replace_callback('/\b(\d{2})\s*$/', fn ($m) => '20'.$m[1], $label);
  })($batch['periodLabel'] ?? null);
@endphp
<body>
  <!-- Header -->
  <div class="head">
    <div class="head-l">
      @if ($logoData)<img src="{{ $logoData }}" alt="InsureHub" />@else<span style="font-size:15px;font-weight:700;color:#0e74e8;">InsureHub</span>@endif
    </div>
    <div class="head-c">
      <div class="company">บริษัท อินชัวร์ฮับ จำกัด</div>
      <div class="subtitle">รายงานผลตอบแทนค่าแนะนำ / ค่าตำแหน่ง <b style="color:#b91c1c;">({{ $variantLabel }})</b></div>
      <div class="subtitle">ประจำเดือน : {{ $periodDisplay ?: ($batch['from'] . ' – ' . $batch['to']) }}</div>
    </div>
    <div class="head-r">
      <div class="qr">@if (!empty($qrData))<img src="{{ $qrData }}" alt="LINE QR" />@endif</div>
      <div class="ask">สอบถามเพิ่มเติม</div>
    </div>
  </div>

  <!-- Agent identity box -->
  <div class="agent-box">
    <div><b>รหัสนายหน้า :</b> <span class="v">{{ $agent['code'] }}</span></div>
    <div><b>ชื่อนายหน้า :</b> <span class="v">{{ $agent['name'] }}</span></div>
    <div><b>ตำแหน่งสายงาน LV :</b> <span class="v">{{ $agent['level'] ?: '—' }}</span></div>
    <div><b>เลขที่บัญชี :</b> <span class="v">{{ $agent['bankAccountNo'] ?: '—' }}</span></div>
    <div><b>ชื่อบัญชี :</b> <span class="v">{{ $agent['bankAccountName'] ?: '—' }}</span></div>
  </div>

  <div class="greeting">
    ขอขอบคุณท่านนายหน้าที่ให้ความร่วมมือด้วยดีเสมอมาและหวังเป็นอย่างยิ่งว่าจะได้รับการตอบรับจากท่านเป็นอย่างดีในโอกาสถัดไป
    ทั้งนี้ทางบริษัทขอนำส่งสรุปค่าแนะนำและค่าตำแหน่ง ประจำเดือน {{ $periodDisplay ?: '' }} ดังนี้
  </div>

  <!-- Main table -->
  <table class="data">
    <thead>
      <tr>
        <th rowspan="2" style="width:3%">ลำดับ</th>
        <th rowspan="2" style="width:8%">เลขที่<br/>ใบสมัคร</th>
        <th rowspan="2" style="width:6%">วันที่<br/>แจ้งงาน</th>
        <th rowspan="2" style="width:9%">รหัสนายหน้า<br/>ผู้แจ้งงาน<br/>(ลูกทีม)</th>
        <th rowspan="2" style="width:5%">Level<br/>สายงาน</th>
        <th rowspan="2" style="width:4%">สายงาน<br/>ติดตัว</th>
        <th rowspan="2" style="width:11%">ชื่อผู้เอาประกัน</th>
        <th rowspan="2" style="width:11%">ประเภทประกัน</th>
        <th colspan="2">เบี้ยประกัน</th>
        <th colspan="2">%ผลประโยชน์</th>
        <th colspan="3">ผลตอบแทน (บาท)</th>
        @if ($showVat)<th rowspan="2" style="width:5%">VAT<br/>7%</th>@endif
        <th rowspan="2" style="width:6%">หัก ณ<br/>ที่จ่าย<br/>3%</th>
        <th rowspan="2" style="width:7%">ยอดจ่าย<br/>สุทธิ</th>
        <th rowspan="2" style="width:7%">หมายเหตุ</th>
      </tr>
      <tr>
        <th style="width:6%">เบี้ย<br/>สุทธิ</th>
        <th style="width:6%">เบี้ย<br/>ทั้งหมด</th>
        <th style="width:5%">ค่า<br/>แนะนำ</th>
        <th style="width:5%">ส่วนต่าง<br/>ค่าตำแหน่ง</th>
        <th style="width:5%">ค่าแนะนำ<br/>(บาท)</th>
        <th style="width:5%">ค่าตำแหน่ง<br/>(บาท)</th>
        <th style="width:5%">รวม<br/>(บาท)</th>
      </tr>
    </thead>
    <tbody>
      @foreach ($rows as $r)
      <tr>
        <td class="c">{{ $r['no'] }}</td>
        <td class="c">{{ $r['applicationNo'] ?: '—' }}</td>
        <td class="c">{{ $r['policyDate'] ?: '—' }}</td>
        <td class="c">{{ $r['sourceCode'] ?: '—' }}</td>
        <td class="c">{{ $r['sourceLevel'] ?: '—' }}</td>
        <td class="c" style="font-weight:700;">{{ $r['ownLine'] ? '✓' : '✗' }}</td>
        <td>{{ $r['customerName'] ?: '—' }}</td>
        <td>{{ $r['productName'] ?: '—' }}</td>
        <td class="num">{{ $money($r['netPremium']) }}</td>
        <td class="num">{{ $money($r['totalPremium']) }}</td>
        <td class="c">{{ $pct($r['referralRatePct']) }}</td>
        <td class="c">{{ $pct($r['overrideRatePct']) }}</td>
        <td class="num @if ($r['referralAmt'] < 0) red @endif">{{ $moneyDash($r['referralAmt']) }}</td>
        <td class="num @if ($r['overrideAmt'] < 0) red @endif">{{ $moneyDash($r['overrideAmt']) }}</td>
        <td class="num @if ($r['gross'] < 0) red @endif">{{ $money($r['gross']) }}</td>
        @if ($showVat)<td class="num">{{ $moneyDash($r['vat']) }}</td>@endif
        <td class="num @if ($r['wht'] < 0) red @endif">{{ $money($r['wht']) }}</td>
        <td class="num @if ($r['payable'] < 0) red @endif">{{ $money($r['payable']) }}</td>
        <td>{{ $r['note'] ?: '' }}</td>
      </tr>
      @endforeach
    </tbody>
    <tfoot>
      <tr>
        {{-- 8 leading text columns: ลำดับ, ใบสมัคร, วันที่, รหัสลูกทีม, Level,
             สายงานติดตัว, ผู้เอาประกัน, ประเภทประกัน — before เบี้ยสุทธิ. --}}
        <td colspan="8" class="c">รวม</td>
        <td class="num">{{ $money($columnTotals['netPremium']) }}</td>
        <td class="num">{{ $money($columnTotals['totalPremium']) }}</td>
        <td></td>
        <td></td>
        <td class="num">{{ $moneyDash($columnTotals['referralAmt']) }}</td>
        <td class="num">{{ $moneyDash($columnTotals['overrideAmt']) }}</td>
        <td class="num">{{ $money($columnTotals['gross']) }}</td>
        @if ($showVat)<td class="num">{{ $moneyDash($columnTotals['vat']) }}</td>@endif
        <td class="num">{{ $money($columnTotals['wht']) }}</td>
        <td class="num">{{ $money($columnTotals['payable']) }}</td>
        <td></td>
      </tr>
    </tfoot>
  </table>

  <!-- Summary block -->
  <div class="summary" style="page-break-inside: avoid;">
    <table>
      <tr>
        <td class="lbl">ยอดหัก ณ ที่จ่าย (3%)</td>
        <td class="base">{{ $moneyDash($summary['whtBase']) }}</td>
        <td class="tax">{{ $moneyDash($summary['whtTotal']) }}</td>
      </tr>
      <tr>
        <td class="lbl">เงินค่าส่งเสริมการขายอื่นๆ (Tax Related)</td>
        <td class="base">{{ $moneyDash($summary['salesPromo']) }}</td>
        <td class="tax"></td>
      </tr>
      <tr class="hl">
        <td class="lbl">ยอดหัก ณ ที่จ่ายรวม</td>
        <td class="base">{{ $moneyDash($summary['whtBase']) }}</td>
        <td class="tax">{{ $moneyDash($summary['whtTotal']) }}</td>
      </tr>
      <tr>
        <td class="lbl">หักอื่นๆ (+) / บวกเงินค่าส่งเสริมการขาย (−) (Non-Tax Related)</td>
        <td class="base"></td>
        <td class="tax">{{ $money($summary['nonTaxDeduct']) }}</td>
      </tr>
      @if ($showVat)
      <tr>
        <td class="lbl">ภาษีมูลค่าเพิ่มทั้งหมด</td>
        <td class="base"></td>
        <td class="tax">{{ $moneyDash($summary['vatTotal']) }}</td>
      </tr>
      @endif
      <tr class="hl">
        <td class="lbl">ยอดเงินโอน</td>
        <td class="base"></td>
        <td class="tax">{{ $money($summary['netTransfer']) }}</td>
      </tr>
    </table>
  </div>

  <!-- Signatures -->
  <div class="sign">
    <div class="sign-cell"><div class="sign-line"></div>จัดเตรียมโดย</div>
    <div class="sign-cell"><div class="sign-line"></div>ผู้สอบทาน</div>
    <div class="sign-cell"><div class="sign-line"></div>ผู้อนุมัติ</div>
  </div>
  <div class="conf">Private and Confidential</div>
</body>
</html>
