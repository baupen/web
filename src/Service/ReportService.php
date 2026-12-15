<?php

namespace App\Service;

use App\Entity\ConstructionSite;
use App\Entity\Craftsman;
use App\Entity\Filter;
use App\Service\Analysis\Database\CraftsmanService;
use App\Service\Analysis\Database\IssueService;
use App\Service\Interfaces\ReportServiceInterface;
use App\Service\Report\Email\ConstructionSiteReport;
use App\Service\Report\Email\CraftsmanDeltaReport;
use App\Service\Report\Email\CraftsmanReport;
use App\Service\Report\Pdf\PdfService;
use App\Service\Report\Pdf\ReportElements;

readonly class ReportService implements ReportServiceInterface
{
    public function __construct(private PdfService $pdfService, private IssueService $issueService, private CraftsmanService $craftsmanService)
    {
    }

    public function generatePdfReport(array $issues, Filter $filter, ReportElements $reportElements, ?string $author = null): string
    {
        set_time_limit(400);
        return $this->pdfService->generatePdfReport($issues, $filter, $reportElements, $author);
    }

    public function createConstructionSiteReport(ConstructionSite $constructionSite, \DateTimeImmutable $comparisonTimestamp): ConstructionSiteReport
    {
        $craftsmanDeltaReportByCraftsman = [];
        $relevantCraftsmen = [];
        foreach ($constructionSite->getCraftsmen() as $craftsman) {
            if (!$craftsman->getIsDeleted()) {
                $relevantCraftsmen[] = $craftsman;
                $craftsmanDeltaReportByCraftsman[$craftsman->getId()] = new CraftsmanDeltaReport($craftsman);
            }
        }

        $this->craftsmanService->findIssueCountByCraftsman($relevantCraftsmen, $craftsmanDeltaReportByCraftsman);

        $rootAlias = 'i';
        $queryBuilder = $this->craftsmanService->getCraftsmanIssuesQueryBuilder($rootAlias, $relevantCraftsmen)->addSelect('identity(' . $rootAlias . '.craftsman) AS craftsman');
        $stateChangeIssues = $this->issueService->getStateChangeIssues($queryBuilder, $rootAlias, $comparisonTimestamp);

        foreach ($stateChangeIssues as $stateChangeIssue) {
            $registeredAt = $stateChangeIssue['registeredAt'];
            $resolvedAt = $stateChangeIssue['resolvedAt'];
            $closedAt = $stateChangeIssue['closedAt'];
            $craftsman = $stateChangeIssue['craftsman'];

            $craftsmanDeltaReport = $craftsmanDeltaReportByCraftsman[$craftsman];

            $this->fillIssueCountDelta($craftsmanDeltaReport, $comparisonTimestamp, $registeredAt, $resolvedAt, $closedAt);
        }

        usort($craftsmanDeltaReportByCraftsman, function (CraftsmanDeltaReport $a, CraftsmanDeltaReport $b): int {
            return $a->getCraftsman()->sort($b->getCraftsman());
        });

        return new ConstructionSiteReport($constructionSite, $comparisonTimestamp, $craftsmanDeltaReportByCraftsman);
    }

    public function createCraftsmanReport(Craftsman $craftsman, ?\DateTimeImmutable $comparisonTimestamp): CraftsmanReport
    {
        $craftsmanDeltaReport = new CraftsmanReport($craftsman, $comparisonTimestamp);
        $craftsmanDeltaReportByCraftsman = [$craftsman->getId() => $craftsmanDeltaReport];
        $relevantCraftsmen[] = $craftsman;

        $this->craftsmanService->findIssueCountByCraftsman($relevantCraftsmen, $craftsmanDeltaReportByCraftsman);

        $rootAlias = 'i';
        $queryComparisonTimestamp = $comparisonTimestamp ?: (new \DateTimeImmutable())->setTimestamp(0);
        $queryBuilder = $this->craftsmanService->getCraftsmanIssuesQueryBuilder($rootAlias, $relevantCraftsmen)->addSelect('identity(' . $rootAlias . '.craftsman) AS craftsman');
        $stateChangeIssues = $this->issueService->getStateChangeIssues($queryBuilder, $rootAlias, $queryComparisonTimestamp);

        foreach ($stateChangeIssues as $stateChangeIssue) {
            $registeredAt = $stateChangeIssue['registeredAt'];
            $resolvedAt = $stateChangeIssue['resolvedAt'];
            $closedAt = $stateChangeIssue['closedAt'];

            $this->fillIssueCountDelta($craftsmanDeltaReport, $queryComparisonTimestamp, $registeredAt, $resolvedAt, $closedAt);
        }

        return $craftsmanDeltaReport;
    }

    private function fillIssueCountDelta(CraftsmanDeltaReport|CraftsmanReport $issueCountDelta, \DateTimeImmutable $timestamp, ?\DateTimeImmutable $registeredAt, ?\DateTimeImmutable $resolvedAt, ?\DateTimeImmutable $closedAt): void
    {
        // (newly) closed -> no longer open
        // (newly) resolved => no longer open
        // (newly) registered

        if ($closedAt) {
            if ($closedAt > $timestamp) {
                $issueCountDelta->setClosedCountDelta($issueCountDelta->getClosedCountDelta() + 1);
            }

            if ($registeredAt < $timestamp) {
                $issueCountDelta->setOpenCountDelta($issueCountDelta->getOpenCountDelta() - 1);
            }
        } elseif ($resolvedAt) {
            if ($resolvedAt > $timestamp) {
                $issueCountDelta->setResolvedCountDelta($issueCountDelta->getResolvedCountDelta() + 1);
            }

            if ($registeredAt < $timestamp) {
                $issueCountDelta->setOpenCountDelta($issueCountDelta->getOpenCountDelta() - 1);
            }
        } elseif ($registeredAt) {
            if ($registeredAt > $timestamp) {
                $issueCountDelta->setOpenCountDelta($issueCountDelta->getOpenCountDelta() + 1);
            }
        }
    }
}
