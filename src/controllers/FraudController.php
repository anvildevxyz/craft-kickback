<?php

declare(strict_types=1);

namespace anvildev\craftkickback\controllers;

use anvildev\craftkickback\helpers\CsvExportHelper;
use anvildev\craftkickback\KickBack;
use anvildev\craftkickback\records\ReferralRecord;
use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Fraud review: list + export. Per-referral approve/reject lives on ReferralElement
 * via element actions on the flagged source (FLAGGED_SOURCE).
 */
class FraudController extends Controller
{
    /**
     * The referral index source the fraud review page opens on.
     */
    public const FLAGGED_SOURCE = 'status:flagged';

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $canManage = Craft::$app->getUser()->checkPermission(KickBack::PERMISSION_MANAGE_REFERRALS);
        $canApprove = Craft::$app->getUser()->checkPermission(KickBack::PERMISSION_APPROVE_REFERRALS);
        if (!$canManage && !$canApprove) {
            throw new ForbiddenHttpException('User is not permitted to perform this action.');
        }

        return true;
    }

    public function actionIndex(): Response
    {
        // Craft 6's bridged element index ignores the template's defaultSource,
        // so the page would open on "All referrals". The source query param works
        // on Craft 5 and 6.
        $request = Craft::$app->getRequest();
        if ($request->getQueryParam('source') === null) {
            $params = $request->getQueryParams();
            unset($params[Craft::$app->getConfig()->getGeneral()->pathParam]);
            $params['source'] = self::FLAGGED_SOURCE;

            return $this->redirect(UrlHelper::cpUrl('kickback/fraud', $params));
        }

        return $this->renderTemplate('kickback/fraud/index');
    }

    public function actionExport(): void
    {
        CsvExportHelper::streamAsDownload(
            ['Referral ID', 'Affiliate ID', 'Order ID', 'Customer Email', 'Status', 'Fraud Flags', 'Date Created'],
            function(int $offset, int $limit): array {
                /** @var ReferralRecord[] $records */
                $records = ReferralRecord::find()
                    ->where(['not', ['fraudFlags' => null]])
                    ->orderBy(['dateCreated' => SORT_DESC])
                    ->offset($offset)
                    ->limit($limit)
                    ->all();

                return array_map(fn($r) => [
                    $r->id,
                    $r->affiliateId,
                    $r->orderId,
                    $r->customerEmail,
                    $r->status,
                    $r->fraudFlags,
                    $r->dateCreated,
                ], $records);
            },
            'fraud-flags-' . date('Y-m-d') . '.csv',
        );
    }
}
