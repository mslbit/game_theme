<?php
/**
 * 兜住 PayPal SaaS section 抛出的签名异常，避免整批 customer/section/load 失败。
 *
 * Copyright © Folix. All rights reserved.
 */

declare(strict_types=1);

namespace Folix\Customer\Plugin\CustomerData;

use Psr\Log\LoggerInterface;

/**
 * customer/section/load 是一次批量请求：任意一个 section 抛异常，整个响应就变成
 * 400，customer / cart / signup-coupons 一起拿不到数据（注册弹窗的"已领券"分支
 * 因此永远不触发）。
 *
 * Magento_PaymentServicesPaypal 的 SdkParams 只捕获
 * InvalidArgumentException|NoSuchEntityException，而未接入 SaaS（没有上传签名
 * 私钥）时 ServicesConnector 抛出的 PrivateKeySignException 继承自 \Exception，
 * 会漏出去。这里把它降级成空参数：私钥配好之后 $proceed() 正常返回，本插件自动失效。
 *
 * 不依赖具体类名做参数类型，以免该 vendor 模块被禁用时这里连带报错。
 */
class PaypalSdkParamsGuard
{
    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @param LoggerInterface $logger
     */
    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param \Magento\PaymentServicesPaypal\CustomerData\SdkParams $subject
     * @param callable $proceed
     * @return array
     */
    public function aroundGetSectionData($subject, callable $proceed): array
    {
        try {
            return (array) $proceed();
        } catch (\Throwable $e) {
            $this->logger->info('payments section unavailable: ' . $e->getMessage());

            return [
                'sdkParams' => [
                    'paypal' => [],
                    'applepay' => [],
                    'googlepay' => [],
                ],
            ];
        }
    }
}
