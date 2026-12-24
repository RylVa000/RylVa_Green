<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Payments\Services;

/**
 * Pembangun dokumen PDF 1.4 vektor murni (tanpa dependensi eksternal) untuk Laporan Keuangan SuperAdmin.
 * Menggunakan palet sage-green RylVa Green (#0F2A1D, #375534, #6B9071, #E7F0E4, #FBF7F4)
 * dengan 4 kartu dashboard atas (ringkasan, donut komposisi, bar kanal, tren pekan),
 * tabel mingguan dengan bar proporsi, serta tabel transaksi berstatus pill multi-halaman.
 */
final class FinancialReportPdfBuilder
{
  private const PAGE_WIDTH = 595.28;
  private const PAGE_HEIGHT = 841.89;
  private const MARGIN_X = 28.0;
  private const MARGIN_TOP = 26.0;
  private const MARGIN_BOTTOM = 42.0;
  private const CONTENT_WIDTH = 539.28; // PAGE_WIDTH - 2 * MARGIN_X

  // Palet RylVa Green (RGB 0..1)
  private const C_BG = [0.984, 0.969, 0.957];           // #FBF7F4
  private const C_WHITE = [1.0, 1.0, 1.0];              // #FFFFFF
  private const C_DARK = [0.059, 0.165, 0.114];         // #0F2A1D
  private const C_PRIMARY = [0.216, 0.333, 0.204];      // #375534
  private const C_SAGE = [0.420, 0.565, 0.443];         // #6B9071
  private const C_SAGE_MID = [0.576, 0.702, 0.569];     // #93B391
  private const C_SAGE_SOFT = [0.906, 0.941, 0.894];    // #E7F0E4
  private const C_SAGE_TINT = [0.957, 0.976, 0.953];    // #F4F9F3
  private const C_BORDER = [0.855, 0.894, 0.851];       // #DAE4D9
  private const C_MUTED = [0.357, 0.420, 0.365];        // #5B6B5D
  private const C_TRACK = [0.914, 0.933, 0.910];        // #E9EEE8
  private const C_PRIOR_BAR = [0.796, 0.835, 0.804];    // #CBD5CD
  private const C_WARN_BG = [1.0, 0.949, 0.910];        // #FFF2E8
  private const C_WARN_INK = [0.604, 0.263, 0.122];     // #9A431F
  private const C_WARN_BAR = [0.863, 0.616, 0.447];     // #DC9D72
  private const C_INFO_BG = [0.918, 0.949, 0.953];      // #EAF2F3
  private const C_INFO_INK = [0.157, 0.322, 0.373];     // #28525F

  /** @var list<string> */
  private array $pages = [];
  private string $stream = '';
  private float $cursorY = 0.0;
  private array $meta = [];

  public function build(array $report, array $transactions, array $meta): string
  {
    $this->pages = [];
    $this->meta = $meta;

    $this->startPage(false);
    $this->drawTitleBanner($report);
    $this->drawTopDashboardCards($report);
    $this->drawStatusStrip($report);
    $this->drawWeeklyTable($report);
    $this->drawRefundReasonsBox($report);
    $this->drawTransactionsTable($transactions);
    $this->finishPage();

    $this->stampFooters();
    return $this->compilePdf($report);
  }

  private function startPage(bool $continuation): void
  {
    $this->stream = '';
    // Latar halaman cream-sage halus
    $this->fillRect(0, 0, self::PAGE_WIDTH, self::PAGE_HEIGHT, self::C_BG);
    // Kartu kanvas utama putih lembut di dalam margin (memberi bingkai rapi seperti referensi)
    $this->roundedRect(
      self::MARGIN_X - 8,
      self::MARGIN_TOP - 8,
      self::CONTENT_WIDTH + 16,
      self::PAGE_HEIGHT - self::MARGIN_TOP - self::MARGIN_BOTTOM + 14,
      10.0,
      self::C_WHITE,
      self::C_BORDER,
      0.8
    );
    $this->cursorY = self::MARGIN_TOP;
    if ($continuation)
    {
      $this->drawContinuationHeader();
    }
  }

  private function finishPage(): void
  {
    $this->pages[] = $this->stream;
    $this->stream = '';
  }

  private function drawTitleBanner(array $report): void
  {
    $x = self::MARGIN_X;
    $y = $this->cursorY;
    $w = self::CONTENT_WIDTH;
    $h = 56.0;

    $this->roundedRect($x, $y, $w, $h, 8.0, self::C_SAGE_SOFT, self::C_BORDER, 0.7);
    // Aksen batang vertikal hijau tua di kiri
    $this->roundedRect($x + 8, $y + 10, 4.0, $h - 20, 2.0, self::C_PRIMARY);

    // Ikon daun sederhana bergaya RylVa Green
    $this->drawLeafIcon($x + 22, $y + 17, 20.0);

    $periodText = 'Periode ' . $this->formatIsoDate($report['start']) . ' - ' . $this->formatIsoDate($report['end']) . ' (WIB)';
    $this->text($x + 48, $y + 23, 'Laporan Keuangan RylVa Green', 15.0, true, self::C_DARK);
    $this->text($x + 48, $y + 39, 'Gudang Pusat  |  Khusus SuperAdmin  |  ' . $periodText, 8.2, false, self::C_PRIMARY);

    // Metadata kanan
    $printedAt = (string) ($this->meta['printedAtWib'] ?? '');
    $actorName = $this->truncate((string) ($this->meta['actorName'] ?? 'SuperAdmin'), 28);
    $this->textRight($x + $w - 12, $y + 22, 'Dicetak: ' . $printedAt, 7.6, false, self::C_MUTED);
    $this->textRight($x + $w - 12, $y + 35, 'SuperAdmin: ' . $actorName, 7.6, true, self::C_DARK);
    $this->textRight($x + $w - 12, $y + 47, 'Pembanding: ' . $this->formatIsoDate($report['previousStart']) . ' - ' . $this->formatIsoDate($report['previousEnd']), 7.2, false, self::C_MUTED);

    $this->cursorY = $y + $h + 10.0;
  }

  private function drawContinuationHeader(): void
  {
    $x = self::MARGIN_X;
    $y = $this->cursorY;
    $w = self::CONTENT_WIDTH;
    $h = 28.0;
    $this->roundedRect($x, $y, $w, $h, 6.0, self::C_SAGE_SOFT, self::C_BORDER, 0.6);
    $this->text($x + 10, $y + 17, 'Laporan Keuangan RylVa Green (Lanjutan)', 10.0, true, self::C_DARK);
    $this->textRight($x + $w - 10, $y + 17, (string) ($this->meta['periodLabel'] ?? ''), 7.8, false, self::C_PRIMARY);
    $this->cursorY = $y + $h + 10.0;
  }

  private function drawTopDashboardCards(array $report): void
  {
    $y = $this->cursorY;
    $h = 148.0;
    $gap = 7.0;
    $w1 = 132.0; // Ringkasan KPI
    $w2 = 134.0; // Komposisi Donut
    $w3 = 136.0; // Kanal Bar Horizontal
    $w4 = self::CONTENT_WIDTH - $w1 - $w2 - $w3 - ($gap * 3); // ~116.28 Tren 4 Pekan

    $x1 = self::MARGIN_X;
    $x2 = $x1 + $w1 + $gap;
    $x3 = $x2 + $w2 + $gap;
    $x4 = $x3 + $w3 + $gap;

    $this->drawSummaryKpiCard($x1, $y, $w1, $h, $report);
    $this->drawCompositionDonutCard($x2, $y, $w2, $h, $report);
    $this->drawChannelsBarCard($x3, $y, $w3, $h, $report);
    $this->drawWeeklyTrendCard($x4, $y, $w4, $h, $report);

    $this->cursorY = $y + $h + 9.0;
  }

  private function drawSummaryKpiCard(float $x, float $y, float $w, float $h, array $report): void
  {
    $this->roundedRect($x, $y, $w, $h, 7.0, self::C_WHITE, self::C_BORDER, 0.7);
    // Header bar sage (persis kotak "Assignments" di referensi)
    $this->roundedRectTop($x, $y, $w, 22.0, 7.0, self::C_SAGE);
    $this->textCenter($x + $w / 2, $y + 14.2, 'Ringkasan Keuangan', 8.5, true, self::C_WHITE);

    $totals = $report['totals'];
    $paid = (int) $totals['paid'];
    $afterRefund = (int) $totals['afterRefund'];
    $refund = (int) $totals['refund'];
    $codPending = (int) ($report['codPending'] ?? 0);
    $reconDiff = (int) ($report['review']['difference'] ?? 0);

    // Sub-banner total tercatat
    $this->roundedRect($x + 6, $y + 27, $w - 12, 24.0, 4.0, self::C_SAGE_SOFT);
    $this->text($x + 11, $y + 36, 'Pembayaran Tercatat', 6.7, false, self::C_MUTED);
    $this->text($x + 11, $y + 47, $this->rupiah($paid), 9.4, true, self::C_DARK);

    $rows = [
      ['Setelah Refund', $this->rupiahCompact($afterRefund), self::C_PRIMARY, self::C_DARK],
      ['Refund Selesai', $this->rupiahCompact($refund), self::C_WARN_BAR, self::C_WARN_INK],
      ['COD Menunggu', $this->rupiahCompact($codPending), self::C_INFO_INK, self::C_INFO_INK],
      ['Selisih Rekons.', $this->rupiahCompact($reconDiff), $reconDiff > 0 ? self::C_WARN_INK : self::C_SAGE, $reconDiff > 0 ? self::C_WARN_INK : self::C_DARK],
    ];
    $rowY = $y + 64.0;
    foreach ($rows as [$label, $val, $dotColor, $valColor])
    {
      $this->fillCircle($x + 11, $rowY - 2.4, 2.6, $dotColor);
      $this->text($x + 17.5, $rowY, $label, 7.2, false, self::C_MUTED);
      $this->textRight($x + $w - 8, $rowY, $val, 7.4, true, $valColor);
      $rowY += 20.5;
    }
  }

  private function drawCompositionDonutCard(float $x, float $y, float $w, float $h, array $report): void
  {
    $this->roundedRect($x, $y, $w, $h, 7.0, self::C_WHITE, self::C_BORDER, 0.7);
    $this->textCenter($x + $w / 2, $y + 15, 'Asal Pembayaran', 8.4, true, self::C_PRIMARY);

    $online = (int) $report['totals']['online'];
    $codPaid = (int) $report['totals']['codPaid'];
    $gross = $online + $codPaid;
    $onlinePct = $gross > 0 ? ($online / $gross) * 100.0 : 0.0;
    $codPct = $gross > 0 ? (100.0 - $onlinePct) : 0.0;

    $cx = $x + $w / 2;
    $cy = $y + 66.0;
    $outerR = 35.0;
    $innerR = 20.0;

    if ($gross <= 0)
    {
      $this->fillCircle($cx, $cy, $outerR, self::C_TRACK);
      $this->fillCircle($cx, $cy, $innerR, self::C_WHITE);
      $this->textCenter($cx, $cy + 2.5, '0%', 10.0, true, self::C_MUTED);
    }
    else
    {
      // Basis penuh COD lunas (sage sedang), lalu sektor Online (hijau tua) di atasnya
      $this->fillCircle($cx, $cy, $outerR, self::C_SAGE_MID);
      if ($online > 0)
      {
        if ($codPaid <= 0)
        {
          $this->fillCircle($cx, $cy, $outerR, self::C_PRIMARY);
        }
        else
        {
          $sweep = ($online / $gross) * 360.0;
          $this->fillPieSlice($cx, $cy, $outerR, 90.0, 90.0 - $sweep, self::C_PRIMARY);
        }
      }
      $this->fillCircle($cx, $cy, $innerR, self::C_WHITE);
      $this->textCenter($cx, $cy + 1.0, number_format($onlinePct, 1, ',', '.') . '%', 9.2, true, self::C_DARK);
      $this->textCenter($cx, $cy + 10.0, 'Online', 6.4, false, self::C_MUTED);
    }

    // Legenda bawah 2 baris rapi
    $legY = $y + 115.0;
    $this->fillCircle($x + 10, $legY - 2.2, 2.6, self::C_PRIMARY);
    $this->text($x + 16, $legY, 'Online (' . number_format($onlinePct, 0) . '%)', 7.0, false, self::C_DARK);
    $this->textRight($x + $w - 8, $legY, $this->rupiahCompact($online), 7.0, true, self::C_DARK);

    $legY += 15.0;
    $this->fillCircle($x + 10, $legY - 2.2, 2.6, self::C_SAGE_MID);
    $this->text($x + 16, $legY, 'COD Lunas (' . number_format($codPct, 0) . '%)', 7.0, false, self::C_DARK);
    $this->textRight($x + $w - 8, $legY, $this->rupiahCompact($codPaid), 7.0, true, self::C_DARK);
  }

  private function drawChannelsBarCard(float $x, float $y, float $w, float $h, array $report): void
  {
    $this->roundedRect($x, $y, $w, $h, 7.0, self::C_WHITE, self::C_BORDER, 0.7);
    $this->textCenter($x + $w / 2, $y + 15, 'Kanal Pembayaran', 8.4, true, self::C_PRIMARY);

    $channels = array_slice(array_values(array_filter(
      $report['channels'] ?? [],
      static fn (array $entry): bool => (int) ($entry['amount'] ?? 0) > 0
    )), 0, 4);

    if (!$channels)
    {
      $this->textCenter($x + $w / 2, $y + 78, 'Belum ada pembayaran', 7.5, false, self::C_MUTED);
      $this->textCenter($x + $w / 2, $y + 90, 'terverifikasi pada periode ini.', 7.5, false, self::C_MUTED);
      return;
    }

    $maxAmount = max(1, ...array_map(static fn (array $c): int => (int) $c['amount'], $channels));
    $labelWidth = 44.0;
    $barX = $x + $labelWidth + 6.0;
    $barMaxW = $w - $labelWidth - 15.0;
    $barY = $y + 31.0;
    $barH = 16.0;
    $step = 26.0;

    $palette = [
      self::C_PRIMARY,
      self::C_SAGE,
      self::C_SAGE_MID,
      [0.694, 0.796, 0.690],
    ];

    foreach ($channels as $idx => $ch)
    {
      $amt = (int) $ch['amount'];
      $ratio = max(0.14, $amt / $maxAmount);
      $bw = $barMaxW * $ratio;
      $shortName = $this->shortChannel((string) $ch['label']);

      $this->textRight($barX - 4.0, $barY + 10.8, $shortName, 6.8, false, self::C_DARK);
      $this->roundedRect($barX, $barY, $barMaxW, $barH, 3.0, self::C_TRACK);
      $this->roundedRect($barX, $barY, $bw, $barH, 3.0, $palette[$idx % count($palette)]);

      $valueLabel = $this->rupiahCompact($amt) . ' (' . (int) $ch['count'] . ')';
      if ($bw >= 46.0)
      {
        $this->textRight($barX + $bw - 4.0, $barY + 10.8, $valueLabel, 6.5, true, self::C_WHITE);
      }
      else
      {
        $this->text($barX + $bw + 3.0, $barY + 10.8, $valueLabel, 6.5, true, self::C_DARK);
      }
      $barY += $step;
    }

    // Garis dasar tipis
    $this->line($barX, $y + $h - 14, $barX + $barMaxW, $y + $h - 14, self::C_BORDER, 0.6);
    $this->text($barX, $y + $h - 6, '0', 6.2, false, self::C_MUTED);
    $this->textRight($barX + $barMaxW, $y + $h - 6, $this->rupiahCompact($maxAmount), 6.2, false, self::C_MUTED);
  }

  private function drawWeeklyTrendCard(float $x, float $y, float $w, float $h, array $report): void
  {
    $this->roundedRect($x, $y, $w, $h, 7.0, self::C_WHITE, self::C_BORDER, 0.7);
    $this->textCenter($x + $w / 2, $y + 15, 'Tren per Pekan', 8.4, true, self::C_PRIMARY);

    $weeks = $report['weeks'] ?? [];
    if (!$weeks)
    {
      $this->textCenter($x + $w / 2, $y + 78, 'Data belum tersedia', 7.4, false, self::C_MUTED);
      return;
    }

    $maxVal = 0;
    foreach ($weeks as $wk)
    {
      $maxVal = max($maxVal, (int) $wk['paid'], (int) $wk['previous']);
    }
    $scale = max(1, $maxVal);
    $baseY = $y + $h - 28.0;
    $plotTop = $y + 34.0;
    $plotH = $baseY - $plotTop;
    $count = count($weeks);
    $innerX = $x + 9.0;
    $innerW = $w - 18.0;
    $slotW = $innerW / $count;
    $barW = min(10.0, max(5.5, $slotW * 0.34));

    $this->line($innerX, $baseY, $innerX + $innerW, $baseY, self::C_BORDER, 0.7);

    $bestPaid = max(array_map(static fn (array $wk): int => (int) $wk['paid'], $weeks));
    foreach ($weeks as $idx => $wk)
    {
      $cx = $innerX + ($idx * $slotW) + ($slotW / 2);
      $prev = (int) $wk['previous'];
      $curr = (int) $wk['paid'];

      $prevH = $prev > 0 ? max(3.0, ($prev / $scale) * $plotH) : 0.0;
      $currH = $curr > 0 ? max(3.0, ($curr / $scale) * $plotH) : 0.0;

      if ($prevH > 0)
      {
        $this->roundedRectTop($cx - $barW - 1.0, $baseY - $prevH, $barW, $prevH, 2.0, self::C_PRIOR_BAR);
      }
      if ($currH > 0)
      {
        $color = ($curr === $bestPaid && $curr > 0) ? self::C_PRIMARY : self::C_SAGE;
        $this->roundedRectTop($cx + 1.0, $baseY - $currH, $barW, $currH, 2.0, $color);
        $this->textCenter($cx + 1.0 + $barW / 2, $baseY - $currH - 3.0, $this->rupiahTiny($curr), 5.8, true, self::C_DARK);
      }
      $this->textCenter($cx, $baseY + 10.0, 'P' . ($idx + 1), 6.8, true, self::C_MUTED);
    }

    // Mini legenda bawah
    $legY = $y + $h - 7.0;
    $this->fillRect($x + 12, $legY - 5.0, 6.0, 5.0, self::C_SAGE);
    $this->text($x + 20, $legY, 'Aktif', 6.3, false, self::C_MUTED);
    $this->fillRect($x + 52, $legY - 5.0, 6.0, 5.0, self::C_PRIOR_BAR);
    $this->text($x + 60, $legY, 'Sebelumnya', 6.3, false, self::C_MUTED);
  }

  private function drawStatusStrip(array $report): void
  {
    $x = self::MARGIN_X;
    $y = $this->cursorY;
    $w = self::CONTENT_WIDTH;
    $h = 22.0;

    $hasAlert = ((int) ($report['refundPending'] ?? 0) > 0) || ((int) ($report['disputedCount'] ?? 0) > 0);
    $this->roundedRect($x, $y, $w, $h, 5.0, $hasAlert ? self::C_WARN_BG : self::C_INFO_BG, self::C_BORDER, 0.5);

    $parts = [
      'COD Menunggu: ' . $this->rupiah((int) ($report['codPending'] ?? 0)) . ' (' . (int) ($report['codPendingCount'] ?? 0) . ')',
      'Refund Belum Cair: ' . $this->rupiah((int) ($report['refundPending'] ?? 0)) . ' (' . (int) ($report['refundPendingCount'] ?? 0) . ')',
      'Sengketa: ' . $this->rupiah((int) ($report['disputedTotal'] ?? 0)) . ' (' . (int) ($report['disputedCount'] ?? 0) . ')',
      'Rekonsiliasi Terbuka: ' . (int) ($report['review']['count'] ?? 0) . ' kasus',
    ];
    $this->text($x + 9, $y + 13.8, implode('   |   ', $parts), 7.1, true, $hasAlert ? self::C_WARN_INK : self::C_INFO_INK);
    $this->cursorY = $y + $h + 10.0;
  }

  private function drawWeeklyTable(array $report): void
  {
    $x = self::MARGIN_X;
    $y = $this->cursorY;
    $w = self::CONTENT_WIDTH;

    $this->text($x, $y + 9, 'Rincian Keuangan per Pekan', 10.0, true, self::C_DARK);
    $this->textRight($x + $w, $y + 9, 'Semua nominal dalam Rupiah (IDR), zona waktu WIB', 7.2, false, self::C_MUTED);
    $y += 15.0;

    // Definisi kolom total = 539.28 pt
    $cols = [
      ['label' => 'Rentang Pekan', 'w' => 104.0, 'align' => 'left'],
      ['label' => 'Pembayaran', 'w' => 76.0, 'align' => 'right'],
      ['label' => 'Online', 'w' => 74.0, 'align' => 'right'],
      ['label' => 'COD Lunas', 'w' => 70.0, 'align' => 'right'],
      ['label' => 'Refund', 'w' => 64.0, 'align' => 'right'],
      ['label' => 'Setelah Refund', 'w' => 78.0, 'align' => 'right'],
      ['label' => 'Porsi', 'w' => 73.28, 'align' => 'center'],
    ];

    $headerH = 22.0;
    $this->roundedRectTop($x, $y, $w, $headerH, 6.0, self::C_SAGE);
    $cx = $x;
    foreach ($cols as $col)
    {
      if ($col['align'] === 'right')
      {
        $this->textRight($cx + $col['w'] - 6, $y + 14.0, $col['label'], 7.6, true, self::C_WHITE);
      }
      elseif ($col['align'] === 'center')
      {
        $this->textCenter($cx + $col['w'] / 2, $y + 14.0, $col['label'], 7.6, true, self::C_WHITE);
      }
      else
      {
        $this->text($cx + 7, $y + 14.0, $col['label'], 7.6, true, self::C_WHITE);
      }
      $cx += $col['w'];
    }
    $y += $headerH;

    $weeks = $report['weeks'] ?? [];
    $gross = max(1, (int) ($report['totals']['paid'] ?? 0));
    $rowH = 21.0;

    foreach ($weeks as $index => $wk)
    {
      $bg = ($index % 2 === 1) ? self::C_SAGE_TINT : self::C_WHITE;
      $this->fillRect($x, $y, $w, $rowH, $bg);
      $this->line($x, $y + $rowH, $x + $w, $y + $rowH, self::C_BORDER, 0.5);

      $paid = (int) $wk['paid'];
      $share = (int) ($report['totals']['paid'] ?? 0) > 0 ? ($paid / $gross) : 0.0;
      $rangeText = $this->formatShortRange((string) $wk['start'], (string) $wk['end']);

      $values = [
        $rangeText,
        $this->rupiah($paid),
        $this->rupiah((int) $wk['online']),
        $this->rupiah((int) $wk['codPaid']),
        $this->rupiah((int) $wk['refund']),
        $this->rupiah((int) $wk['afterRefund']),
      ];
      $cx = $x;
      for ($i = 0; $i < 6; $i++)
      {
        $col = $cols[$i];
        $bold = ($i === 0 || $i === 5);
        if ($col['align'] === 'right')
        {
          $this->textRight($cx + $col['w'] - 6, $y + 13.5, $values[$i], 7.4, $bold, self::C_DARK);
        }
        else
        {
          $this->text($cx + 7, $y + 13.5, $values[$i], 7.4, $bold, self::C_DARK);
        }
        $cx += $col['w'];
      }

      // Progress bar proporsi inline (terinspirasi kolom Grade pada referensi)
      $barPadX = $cx + 6.0;
      $barW = $cols[6]['w'] - 12.0;
      $barH = 9.0;
      $barY = $y + ($rowH - $barH) / 2;
      $this->roundedRect($barPadX, $barY, $barW, $barH, 4.5, self::C_TRACK);
      if ($share > 0.0)
      {
        $fillW = max(9.0, $barW * min(1.0, $share));
        $this->roundedRect($barPadX, $barY, $fillW, $barH, 4.5, self::C_SAGE_MID);
      }
      $pctText = number_format($share * 100.0, 0) . '%';
      $this->textRight($barPadX + $barW - 3.5, $barY + 6.9, $pctText, 6.2, true, $share >= 0.78 ? self::C_WHITE : self::C_DARK);

      $y += $rowH;
    }

    // Baris Total
    $totals = $report['totals'];
    $this->roundedRectBottom($x, $y, $w, 22.0, 6.0, self::C_SAGE_SOFT, self::C_BORDER, 0.6);
    $totalVals = [
      'Total Periode',
      $this->rupiah((int) $totals['paid']),
      $this->rupiah((int) $totals['online']),
      $this->rupiah((int) $totals['codPaid']),
      $this->rupiah((int) $totals['refund']),
      $this->rupiah((int) $totals['afterRefund']),
      '100%',
    ];
    $cx = $x;
    foreach ($cols as $i => $col)
    {
      if ($col['align'] === 'right')
      {
        $this->textRight($cx + $col['w'] - 6, $y + 14.0, $totalVals[$i], 7.6, true, self::C_DARK);
      }
      elseif ($col['align'] === 'center')
      {
        $this->textCenter($cx + $col['w'] / 2, $y + 14.0, $totalVals[$i], 7.4, true, self::C_PRIMARY);
      }
      else
      {
        $this->text($cx + 7, $y + 14.0, $totalVals[$i], 7.6, true, self::C_DARK);
      }
      $cx += $col['w'];
    }

    // Garis border luar kiri & kanan tabel
    $this->line($x, $this->cursorY + 15.0 + $headerH, $x, $y, self::C_BORDER, 0.6);
    $this->line($x + $w, $this->cursorY + 15.0 + $headerH, $x + $w, $y, self::C_BORDER, 0.6);

    $this->cursorY = $y + 22.0 + 10.0;
  }

  private function drawRefundReasonsBox(array $report): void
  {
    $reasons = $report['refundReasons'] ?? [];
    $x = self::MARGIN_X;
    $y = $this->cursorY;
    $w = self::CONTENT_WIDTH;
    $totalRefund = max(1, (int) ($report['totals']['refund'] ?? 0));

    if (!$reasons)
    {
      $h = 22.0;
      $this->roundedRect($x, $y, $w, $h, 6.0, self::C_SAGE_TINT, self::C_BORDER, 0.5);
      $this->text($x + 10, $y + 13.8, 'Alasan Refund Selesai: Belum ada refund selesai pada periode ini.', 7.4, false, self::C_MUTED);
      $this->cursorY = $y + $h + 10.0;
      return;
    }

    $entries = array_slice($reasons, 0, 4, true);
    $boxH = 22.0 + count($entries) * 16.0;
    $this->roundedRect($x, $y, $w, $boxH, 6.0, self::C_WHITE, self::C_BORDER, 0.6);
    $this->text($x + 10, $y + 14, 'Alasan Refund Selesai', 8.2, true, self::C_PRIMARY);

    $reasonLabels = $this->meta['reasonLabels'] ?? [];
    $ry = $y + 28.0;
    foreach ($entries as $code => $amount)
    {
      $label = $this->truncate((string) ($reasonLabels[$code] ?? $code), 34);
      $amt = (int) $amount;
      $ratio = min(1.0, $amt / $totalRefund);

      $this->text($x + 10, $ry, $label, 7.3, false, self::C_DARK);
      $barX = $x + 185.0;
      $barW = 240.0;
      $this->roundedRect($barX, $ry - 6.5, $barW, 7.0, 3.5, self::C_TRACK);
      $this->roundedRect($barX, $ry - 6.5, max(8.0, $barW * $ratio), 7.0, 3.5, self::C_WARN_BAR);
      $this->textRight($x + $w - 10, $ry, $this->rupiah($amt) . ' (' . number_format($ratio * 100.0, 1, ',', '.') . '%)', 7.3, true, self::C_WARN_INK);
      $ry += 16.0;
    }
    $this->cursorY = $y + $boxH + 10.0;
  }

  private function drawTransactionsTable(array $transactions): void
  {
    $x = self::MARGIN_X;
    $w = self::CONTENT_WIDTH;
    $cols = [
      ['label' => 'Tanggal WIB', 'w' => 76.0, 'align' => 'left'],
      ['label' => 'No. Pesanan', 'w' => 84.0, 'align' => 'left'],
      ['label' => 'Metode / Sebab', 'w' => 112.0, 'align' => 'left'],
      ['label' => 'Status', 'w' => 78.0, 'align' => 'center'],
      ['label' => 'Referensi', 'w' => 88.0, 'align' => 'left'],
      ['label' => 'Nominal (Rp)', 'w' => 64.0, 'align' => 'right'],
      ['label' => 'Skala', 'w' => 37.28, 'align' => 'center'],
    ];
    $headerH = 21.0;
    $rowH = 20.0;
    $bottomLimit = self::PAGE_HEIGHT - self::MARGIN_BOTTOM - 16.0;

    // Pastikan judul + header + minimal 2 baris muat di halaman aktif
    if ($this->cursorY + 16.0 + $headerH + ($rowH * 2) > $bottomLimit)
    {
      $this->finishPage();
      $this->startPage(true);
    }

    $this->text($x, $this->cursorY + 9, 'Daftar Transaksi Pembayaran Terverifikasi & Refund Selesai', 10.0, true, self::C_DARK);
    $this->textRight($x + $w, $this->cursorY + 9, count($transactions) . ' transaksi tercatat (tanpa PII pelanggan)', 7.2, false, self::C_MUTED);
    $this->cursorY += 15.0;

    $drawHeader = function () use ($x, $w, $cols, $headerH): void
    {
      $y = $this->cursorY;
      $this->roundedRectTop($x, $y, $w, $headerH, 6.0, self::C_SAGE);
      $cx = $x;
      foreach ($cols as $col)
      {
        if ($col['align'] === 'right')
        {
          $this->textRight($cx + $col['w'] - 5, $y + 13.5, $col['label'], 7.4, true, self::C_WHITE);
        }
        elseif ($col['align'] === 'center')
        {
          $this->textCenter($cx + $col['w'] / 2, $y + 13.5, $col['label'], 7.4, true, self::C_WHITE);
        }
        else
        {
          $this->text($cx + 6, $y + 13.5, $col['label'], 7.4, true, self::C_WHITE);
        }
        $cx += $col['w'];
      }
      $this->cursorY += $headerH;
    };

    $drawHeader();

    if (!$transactions)
    {
      $y = $this->cursorY;
      $this->roundedRectBottom($x, $y, $w, 26.0, 6.0, self::C_SAGE_TINT, self::C_BORDER, 0.6);
      $this->textCenter($x + $w / 2, $y + 15.5, 'Belum ada pembayaran terverifikasi atau refund selesai pada periode ini.', 7.6, false, self::C_MUTED);
      $this->cursorY = $y + 26.0;
      return;
    }

    $maxNominal = max(1, ...array_map(static fn (array $tx): int => (int) ($tx['nominal'] ?? 0), $transactions));
    $tableTopOnPage = $this->cursorY;

    foreach ($transactions as $idx => $tx)
    {
      if ($this->cursorY + $rowH > $bottomLimit)
      {
        // Tutup border vertikal halaman sekarang lalu lanjut halaman baru
        $this->line($x, $tableTopOnPage, $x, $this->cursorY, self::C_BORDER, 0.6);
        $this->line($x + $w, $tableTopOnPage, $x + $w, $this->cursorY, self::C_BORDER, 0.6);
        $this->line($x, $this->cursorY, $x + $w, $this->cursorY, self::C_BORDER, 0.6);
        $this->finishPage();
        $this->startPage(true);
        $drawHeader();
        $tableTopOnPage = $this->cursorY;
      }

      $y = $this->cursorY;
      $bg = ($idx % 2 === 1) ? self::C_SAGE_TINT : self::C_WHITE;
      $this->fillRect($x, $y, $w, $rowH, $bg);
      $this->line($x, $y + $rowH, $x + $w, $y + $rowH, self::C_BORDER, 0.45);

      $isRefund = ($tx['direction'] ?? 'MASUK') === 'KELUAR';
      $nominal = (int) ($tx['nominal'] ?? 0);
      $cx = $x;

      // Col 0: Tanggal WIB
      $this->text($cx + 6, $y + 12.8, $this->truncate((string) ($tx['timeWib'] ?? '-'), 16), 6.9, false, self::C_MUTED);
      $cx += $cols[0]['w'];

      // Col 1: Nomor Pesanan
      $this->text($cx + 6, $y + 12.8, $this->truncate((string) ($tx['orderNo'] ?? '-'), 18), 7.0, true, self::C_DARK);
      $cx += $cols[1]['w'];

      // Col 2: Metode / Sebab
      $this->text($cx + 6, $y + 12.8, $this->truncate((string) ($tx['detail'] ?? '-'), 24), 7.0, false, self::C_DARK);
      $cx += $cols[2]['w'];

      // Col 3: Status Pill berwarna lembut (persis pill Completed/Pending di referensi!)
      $pillW = $cols[3]['w'] - 10.0;
      $pillH = 12.0;
      $pillX = $cx + 5.0;
      $pillY = $y + ($rowH - $pillH) / 2;
      $this->roundedRect($pillX, $pillY, $pillW, $pillH, 6.0, $isRefund ? self::C_WARN_BG : self::C_SAGE_SOFT);
      $this->textCenter(
        $pillX + $pillW / 2,
        $pillY + 8.3,
        $isRefund ? 'Refund Selesai' : 'Terverifikasi',
        6.5,
        true,
        $isRefund ? self::C_WARN_INK : self::C_PRIMARY
      );
      $cx += $cols[3]['w'];

      // Col 4: Referensi
      $this->text($cx + 6, $y + 12.8, $this->truncate((string) ($tx['reference'] ?? '-'), 19), 6.6, false, self::C_MUTED);
      $cx += $cols[4]['w'];

      // Col 5: Nominal
      $amountText = ($isRefund ? '- ' : '') . $this->rupiah($nominal);
      $this->textRight($cx + $cols[5]['w'] - 5, $y + 12.8, $amountText, 7.0, true, $isRefund ? self::C_WARN_INK : self::C_DARK);
      $cx += $cols[5]['w'];

      // Col 6: Mini progress bar skala relatif
      $bX = $cx + 4.0;
      $bW = $cols[6]['w'] - 8.0;
      $bH = 6.5;
      $bY = $y + ($rowH - $bH) / 2;
      $this->roundedRect($bX, $bY, $bW, $bH, 3.2, self::C_TRACK);
      $ratio = max(0.15, min(1.0, $nominal / $maxNominal));
      $this->roundedRect($bX, $bY, $bW * $ratio, $bH, 3.2, $isRefund ? self::C_WARN_BAR : self::C_SAGE_MID);

      $this->cursorY += $rowH;
    }

    $this->line($x, $tableTopOnPage, $x, $this->cursorY, self::C_BORDER, 0.6);
    $this->line($x + $w, $tableTopOnPage, $x + $w, $this->cursorY, self::C_BORDER, 0.6);
  }

  private function stampFooters(): void
  {
    $totalPages = count($this->pages);
    $note = 'Catatan: Setelah refund bukan laba bersih (belum mencakup HPP/biaya). COD menunggu & refund belum cair tidak dihitung dalam arus selesai.';
    foreach ($this->pages as $idx => $content)
    {
      $this->stream = $content;
      $fy = self::PAGE_HEIGHT - 22.0;
      $this->line(self::MARGIN_X, $fy - 10.0, self::MARGIN_X + self::CONTENT_WIDTH, $fy - 10.0, self::C_BORDER, 0.5);
      $this->text(self::MARGIN_X, $fy - 1.0, $note, 6.3, false, self::C_MUTED);
      $this->text(self::MARGIN_X, $fy + 9.0, 'RylVa Green - Gudang Pusat  |  Dokumen Keuangan SuperAdmin (Teraudit)', 6.8, true, self::C_PRIMARY);
      $this->textRight(
        self::MARGIN_X + self::CONTENT_WIDTH,
        $fy + 9.0,
        'Halaman ' . ($idx + 1) . ' dari ' . $totalPages,
        6.8,
        true,
        self::C_MUTED
      );
      $this->pages[$idx] = $this->stream;
    }
    $this->stream = '';
  }

  private function compilePdf(array $report): string
  {
    $objects = [];
    $addObject = static function (string $body) use (&$objects): int
    {
      $objects[] = $body;
      return count($objects);
    };

    // 1: Catalog, 2: Pages, 3: Font Regular, 4: Font Bold
    $catalogId = $addObject('');
    $pagesId = $addObject('');
    $fontRegularId = $addObject('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
    $fontBoldId = $addObject('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');

    $pageIds = [];
    foreach ($this->pages as $pageStream)
    {
      $useZlib = function_exists('gzcompress');
      $encoded = $useZlib ? gzcompress($pageStream, 6) : $pageStream;
      if ($encoded === false)
      {
        $useZlib = false;
        $encoded = $pageStream;
      }
      $filter = $useZlib ? ' /Filter /FlateDecode' : '';
      $contentId = $addObject(
        '<< /Length ' . strlen($encoded) . $filter . " >>\nstream\n" . $encoded . "\nendstream"
      );
      $pageIds[] = $addObject(sprintf(
        '<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 %d 0 R /F2 %d 0 R >> >> /Contents %d 0 R >>',
        $pagesId,
        self::PAGE_WIDTH,
        self::PAGE_HEIGHT,
        $fontRegularId,
        $fontBoldId,
        $contentId
      ));
    }

    $title = $this->pdfString('Laporan Keuangan RylVa Green ' . ($report['start'] ?? '') . ' sd ' . ($report['end'] ?? ''));
    $infoId = $addObject('<< /Title ' . $title . ' /Author (RylVa Green) /Creator (RylVa Green FinancialReportPdfBuilder) >>');

    $objects[$catalogId - 1] = sprintf('<< /Type /Catalog /Pages %d 0 R >>', $pagesId);
    $kids = implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageIds));
    $objects[$pagesId - 1] = sprintf('<< /Type /Pages /Kids [ %s ] /Count %d >>', $kids, count($pageIds));

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0];
    foreach ($objects as $index => $body)
    {
      $offsets[] = strlen($pdf);
      $pdf .= ($index + 1) . " 0 obj\n" . $body . "\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++)
    {
      $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= sprintf(
      "trailer\n<< /Size %d /Root %d 0 R /Info %d 0 R >>\nstartxref\n%d\n%%%%EOF\n",
      count($objects) + 1,
      $catalogId,
      $infoId,
      $xrefOffset
    );
    return $pdf;
  }

  // ===== Primitif Vektor PDF (koordinat asal kiri-atas -> dikonversi ke kiri-bawah PDF) =====

  private function pdfY(float $topY): float
  {
    return self::PAGE_HEIGHT - $topY;
  }

  private function fillRect(float $x, float $y, float $w, float $h, array $rgb): void
  {
    $this->stream .= sprintf(
      "q %.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f Q\n",
      $rgb[0], $rgb[1], $rgb[2],
      $x, $this->pdfY($y + $h), $w, $h
    );
  }

  private function line(float $x1, float $y1, float $x2, float $y2, array $rgb, float $width = 0.6): void
  {
    $this->stream .= sprintf(
      "q %.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S Q\n",
      $rgb[0], $rgb[1], $rgb[2], $width,
      $x1, $this->pdfY($y1), $x2, $this->pdfY($y2)
    );
  }

  private function roundedRect(
    float $x,
    float $y,
    float $w,
    float $h,
    float $r,
    ?array $fill = null,
    ?array $stroke = null,
    float $strokeW = 0.6
  ): void
  {
    $r = min($r, $w / 2, $h / 2);
    $k = $r * 0.55228475;
    $x0 = $x;
    $x1 = $x + $w;
    $yTop = $this->pdfY($y);
    $yBot = $this->pdfY($y + $h);

    $path = sprintf("%.2F %.2F m\n", $x0 + $r, $yTop);
    $path .= sprintf("%.2F %.2F l\n", $x1 - $r, $yTop);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x1 - $r + $k, $yTop, $x1, $yTop - $r + $k, $x1, $yTop - $r);
    $path .= sprintf("%.2F %.2F l\n", $x1, $yBot + $r);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x1, $yBot + $r - $k, $x1 - $r + $k, $yBot, $x1 - $r, $yBot);
    $path .= sprintf("%.2F %.2F l\n", $x0 + $r, $yBot);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x0 + $r - $k, $yBot, $x0, $yBot + $r - $k, $x0, $yBot + $r);
    $path .= sprintf("%.2F %.2F l\n", $x0, $yTop - $r);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x0, $yTop - $r + $k, $x0 + $r - $k, $yTop, $x0 + $r, $yTop);

    $this->paintPath($path, $fill, $stroke, $strokeW);
  }

  private function roundedRectTop(float $x, float $y, float $w, float $h, float $r, array $fill): void
  {
    $r = min($r, $w / 2, $h);
    $k = $r * 0.55228475;
    $x0 = $x;
    $x1 = $x + $w;
    $yTop = $this->pdfY($y);
    $yBot = $this->pdfY($y + $h);

    $path = sprintf("%.2F %.2F m\n", $x0 + $r, $yTop);
    $path .= sprintf("%.2F %.2F l\n", $x1 - $r, $yTop);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x1 - $r + $k, $yTop, $x1, $yTop - $r + $k, $x1, $yTop - $r);
    $path .= sprintf("%.2F %.2F l\n", $x1, $yBot);
    $path .= sprintf("%.2F %.2F l\n", $x0, $yBot);
    $path .= sprintf("%.2F %.2F l\n", $x0, $yTop - $r);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x0, $yTop - $r + $k, $x0 + $r - $k, $yTop, $x0 + $r, $yTop);

    $this->paintPath($path, $fill, null, 0.0);
  }

  private function roundedRectBottom(
    float $x,
    float $y,
    float $w,
    float $h,
    float $r,
    array $fill,
    ?array $stroke = null,
    float $strokeW = 0.6
  ): void
  {
    $r = min($r, $w / 2, $h);
    $k = $r * 0.55228475;
    $x0 = $x;
    $x1 = $x + $w;
    $yTop = $this->pdfY($y);
    $yBot = $this->pdfY($y + $h);

    $path = sprintf("%.2F %.2F m\n", $x0, $yTop);
    $path .= sprintf("%.2F %.2F l\n", $x1, $yTop);
    $path .= sprintf("%.2F %.2F l\n", $x1, $yBot + $r);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x1, $yBot + $r - $k, $x1 - $r + $k, $yBot, $x1 - $r, $yBot);
    $path .= sprintf("%.2F %.2F l\n", $x0 + $r, $yBot);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $x0 + $r - $k, $yBot, $x0, $yBot + $r - $k, $x0, $yBot + $r);
    $path .= sprintf("%.2F %.2F l\n", $x0, $yTop);

    $this->paintPath($path, $fill, $stroke, $strokeW);
  }

  private function fillCircle(float $cx, float $cy, float $r, array $fill): void
  {
    $py = $this->pdfY($cy);
    $k = $r * 0.55228475;
    $path = sprintf("%.2F %.2F m\n", $cx, $py + $r);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $cx + $k, $py + $r, $cx + $r, $py + $k, $cx + $r, $py);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $cx + $r, $py - $k, $cx + $k, $py - $r, $cx, $py - $r);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $cx - $k, $py - $r, $cx - $r, $py - $k, $cx - $r, $py);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $cx - $r, $py + $k, $cx - $k, $py + $r, $cx, $py + $r);
    $this->paintPath($path, $fill, null, 0.0);
  }

  private function fillPieSlice(float $cx, float $cy, float $r, float $startDeg, float $endDeg, array $fill): void
  {
    $py = $this->pdfY($cy);
    $steps = max(12, (int) ceil(abs($endDeg - $startDeg) / 6.0));
    $path = sprintf("%.2F %.2F m\n", $cx, $py);
    for ($i = 0; $i <= $steps; $i++)
    {
      $deg = $startDeg + (($endDeg - $startDeg) * ($i / $steps));
      $rad = deg2rad($deg);
      $px = $cx + $r * cos($rad);
      $qy = $py + $r * sin($rad);
      $path .= sprintf("%.2F %.2F l\n", $px, $qy);
    }
    $path .= "h\n";
    $this->paintPath($path, $fill, null, 0.0);
  }

  private function drawLeafIcon(float $x, float $y, float $size): void
  {
    $cx = $x + $size / 2;
    $cy = $y + $size / 2;
    $this->fillCircle($cx, $cy, $size / 2, self::C_PRIMARY);
    // Daun putih vektor sederhana di dalam lingkaran
    $py = $this->pdfY($cy);
    $r = $size * 0.28;
    $path = sprintf("%.2F %.2F m\n", $cx - $r * 0.7, $py - $r * 0.7);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $cx - $r, $py + $r * 0.5, $cx + $r * 0.2, $py + $r, $cx + $r * 0.9, $py + $r * 0.9);
    $path .= sprintf("%.2F %.2F %.2F %.2F %.2F %.2F c\n", $cx + $r, $py - $r * 0.2, $cx + $r * 0.3, $py - $r, $cx - $r * 0.7, $py - $r * 0.7);
    $this->paintPath($path, self::C_SAGE_SOFT, null, 0.0);
    $this->line($cx - $r * 0.7, $cy + $r * 0.7, $cx + $r * 0.5, $cy - $r * 0.5, self::C_PRIMARY, 1.0);
  }

  private function paintPath(string $path, ?array $fill, ?array $stroke, float $strokeW): void
  {
    $op = match (true)
    {
      $fill !== null && $stroke !== null => 'B',
      $fill !== null => 'f',
      default => 'S',
    };
    $cmd = "q\n";
    if ($fill !== null)
    {
      $cmd .= sprintf("%.3F %.3F %.3F rg\n", $fill[0], $fill[1], $fill[2]);
    }
    if ($stroke !== null)
    {
      $cmd .= sprintf("%.3F %.3F %.3F RG %.2F w\n", $stroke[0], $stroke[1], $stroke[2], $strokeW);
    }
    $cmd .= $path . $op . "\nQ\n";
    $this->stream .= $cmd;
  }

  private function text(float $x, float $y, string $text, float $size, bool $bold, array $rgb): void
  {
    $font = $bold ? 'F2' : 'F1';
    $clean = $this->pdfString($text);
    $this->stream .= sprintf(
      "q %.3F %.3F %.3F rg BT /%s %.2F Tf %.2F %.2F Td %s Tj ET Q\n",
      $rgb[0], $rgb[1], $rgb[2],
      $font, $size,
      $x, $this->pdfY($y),
      $clean
    );
  }

  private function textRight(float $rightX, float $y, string $text, float $size, bool $bold, array $rgb): void
  {
    $width = $this->measureText($text, $size, $bold);
    $this->text($rightX - $width, $y, $text, $size, $bold, $rgb);
  }

  private function textCenter(float $centerX, float $y, string $text, float $size, bool $bold, array $rgb): void
  {
    $width = $this->measureText($text, $size, $bold);
    $this->text($centerX - ($width / 2), $y, $text, $size, $bold, $rgb);
  }

  private function measureText(string $text, float $size, bool $bold): float
  {
    $sanitized = $this->sanitizeAscii($text);
    $units = 0.0;
    $len = strlen($sanitized);
    for ($i = 0; $i < $len; $i++)
    {
      $ch = $sanitized[$i];
      $units += match (true)
      {
        in_array($ch, ['i', 'l', 'I', '!', '.', ',', ':', ';', '|', "'", ' '], true) => 0.28,
        in_array($ch, ['f', 'j', 'r', 't', '(', ')', '-', '/'], true) => 0.34,
        in_array($ch, ['m', 'w', 'M', 'W', 'G', 'O', 'Q', '%'], true) => 0.80,
        ctype_upper($ch) => 0.68,
        ctype_digit($ch) => 0.56,
        default => 0.53,
      };
    }
    return $units * $size * ($bold ? 1.05 : 1.0);
  }

  private function pdfString(string $text): string
  {
    $safe = $this->sanitizeAscii($text);
    $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $safe);
    return '(' . $escaped . ')';
  }

  private function sanitizeAscii(string $text): string
  {
    $replaced = str_replace(
      ["\r", "\n", "\t", '–', '—', '·', '…', '−', '“', '”', '‘', '’'],
      [' ', ' ', ' ', '-', '-', '|', '...', '-', '"', '"', "'", "'"],
      $text
    );
    return preg_replace('/[^\x20-\x7E]/', '', $replaced) ?? '';
  }

  private function truncate(string $text, int $max): string
  {
    $clean = $this->sanitizeAscii($text);
    return strlen($clean) > $max ? substr($clean, 0, $max - 3) . '...' : $clean;
  }

  private function rupiah(int $amount): string
  {
    return 'Rp ' . number_format($amount, 0, ',', '.');
  }

  private function rupiahCompact(int $amount): string
  {
    if ($amount >= 1000000000)
    {
      return 'Rp ' . number_format($amount / 1000000000, 1, ',', '.') . ' M';
    }
    if ($amount >= 1000000)
    {
      return 'Rp ' . number_format($amount / 1000000, 2, ',', '.') . ' jt';
    }
    return $this->rupiah($amount);
  }

  private function rupiahTiny(int $amount): string
  {
    if ($amount >= 1000000)
    {
      return number_format($amount / 1000000, 1, ',', '.') . 'jt';
    }
    if ($amount >= 1000)
    {
      return (int) round($amount / 1000) . 'rb';
    }
    return (string) $amount;
  }

  private function shortChannel(string $label): string
  {
    return match ($label)
    {
      'Virtual Account' => 'Virtual Acc.',
      'Kartu Kredit / Debit' => 'Kartu',
      'Transfer Bank' => 'Transfer',
      default => $this->truncate($label, 12),
    };
  }

  private function formatIsoDate(string $iso): string
  {
    $months = ['01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr', '05' => 'Mei', '06' => 'Jun',
      '07' => 'Jul', '08' => 'Agu', '09' => 'Sep', '10' => 'Okt', '11' => 'Nov', '12' => 'Des'];
    $parts = explode('-', $iso);
    if (count($parts) !== 3)
    {
      return $iso;
    }
    return (int) $parts[2] . ' ' . ($months[$parts[1]] ?? $parts[1]) . ' ' . $parts[0];
  }

  private function formatShortRange(string $start, string $end): string
  {
    $months = ['01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr', '05' => 'Mei', '06' => 'Jun',
      '07' => 'Jul', '08' => 'Agu', '09' => 'Sep', '10' => 'Okt', '11' => 'Nov', '12' => 'Des'];
    $s = explode('-', $start);
    $e = explode('-', $end);
    if (count($s) !== 3 || count($e) !== 3)
    {
      return $start . ' - ' . $end;
    }
    if ($start === $end)
    {
      return (int) $s[2] . ' ' . ($months[$s[1]] ?? $s[1]);
    }
    if ($s[1] === $e[1])
    {
      return (int) $s[2] . '-' . (int) $e[2] . ' ' . ($months[$e[1]] ?? $e[1]);
    }
    return (int) $s[2] . ' ' . ($months[$s[1]] ?? $s[1]) . '-' . (int) $e[2] . ' ' . ($months[$e[1]] ?? $e[1]);
  }
}
