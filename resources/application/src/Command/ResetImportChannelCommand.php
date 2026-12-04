<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\ShippingMethodInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use Sylius\Component\Core\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Core\Repository\ShippingMethodRepositoryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsCommand(
    name: 'sylius:import:channel:reset',
    description: 'Remove one imported shop channel and its catalog so fixtures can load again',
)]
final class ResetImportChannelCommand extends Command
{
    /**
     * Dispatched before the imported data is flushed away, so the app can remove what it attached to the
     * imported shop. GenericEvent subject: the channel code; arguments: "prefix" and "keep_channel".
     */
    public const RESET_EVENT = 'import.channel_reset';

    /**
     * @param ChannelRepositoryInterface<ChannelInterface>                 $channelRepository
     * @param PaymentMethodRepositoryInterface<PaymentMethodInterface>     $paymentMethodRepository
     * @param ShippingMethodRepositoryInterface<ShippingMethodInterface>   $shippingMethodRepository
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ChannelRepositoryInterface $channelRepository,
        private readonly PaymentMethodRepositoryInterface $paymentMethodRepository,
        private readonly ShippingMethodRepositoryInterface $shippingMethodRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('code', InputArgument::REQUIRED, 'Channel code (e.g. COCORICO)')
            ->addOption('prefix', null, InputOption::VALUE_REQUIRED, 'Product and taxon code prefix (defaults to the lowercased channel code)')
            ->addOption('shop-email', null, InputOption::VALUE_REQUIRED, 'Imported shop user email to remove')
            ->addOption('keep-channel', null, InputOption::VALUE_NONE, 'Shared channel (e.g. WEB_STORE): only remove the prefixed catalog, keep the channel and its other data')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $code = strtoupper(trim((string) $input->getArgument('code')));
        $prefix = strtolower(trim((string) ($input->getOption('prefix') ?? '')));

        if ('' === $prefix) {
            $prefix = strtolower($code);
        }

        $prefix = rtrim($prefix, '_');
        $shopEmail = trim((string) ($input->getOption('shop-email') ?? ''));

        if (!$this->isSyliusChannelSchemaInstalled()) {
            $io->comment('Sylius schema is not installed (sylius_channel missing) — skipping database cleanup.');

            return Command::SUCCESS;
        }

        /** @var ChannelInterface|null $channel */
        $channel = $this->channelRepository->findOneBy(['code' => $code]);

        if ($input->getOption('keep-channel')) {
            $io->comment(\sprintf('Removing catalog prefixed %s from channel %s (channel kept).', $prefix, $code));

            $this->dispatchResetEvent($code, $prefix, true);
            $this->removeImportShopUser($shopEmail);
            $this->removeOrdersWithProductPrefix($prefix);
            $this->removeProductsByPrefix($prefix);
            $this->releaseMenuTaxons($prefix);
            $this->entityManager->flush();

            $this->removeTaxons($prefix);
            $this->entityManager->flush();

            $io->success(\sprintf('Catalog %s removed from channel %s.', $prefix, $code));

            return Command::SUCCESS;
        }

        if (null === $channel) {
            $io->comment(\sprintf(
                'Channel %s does not exist — cleaning orphaned catalog (prefix %s).',
                $code,
                $prefix,
            ));

            $this->dispatchResetEvent($code, $prefix, false);
            $this->removeImportShopUser($shopEmail);
            $this->removeProductsByPrefix($prefix);
            $this->releaseMenuTaxons($prefix);
            $this->entityManager->flush();
            $this->removeTaxons($prefix);
            $this->entityManager->flush();

            $io->success(\sprintf('Orphaned catalog cleaned for prefix %s.', $prefix));

            return Command::SUCCESS;
        }

        $io->comment(\sprintf('Resetting channel %s (prefix %s).', $code, $prefix));

        $this->dispatchResetEvent($code, $prefix, false);
        $this->removeImportShopUser($shopEmail);
        $this->removeOrders($channel);
        $this->removeProducts($channel, $prefix);
        $this->detachPaymentAndShipping($channel);
        $channel->setMenuTaxon(null);
        $this->entityManager->flush();

        $this->entityManager->remove($channel);
        $this->releaseMenuTaxons($prefix);
        $this->entityManager->flush();

        $this->removeTaxons($prefix);
        $this->entityManager->flush();

        $io->success(\sprintf('Channel %s reset.', $code));

        return Command::SUCCESS;
    }

    private function isSyliusChannelSchemaInstalled(): bool
    {
        try {
            return $this->entityManager->getConnection()->createSchemaManager()->tablesExist(['sylius_channel']);
        } catch (\Throwable) {
            return false;
        }
    }

    private function dispatchResetEvent(string $channelCode, string $prefix, bool $keepChannel): void
    {
        $this->eventDispatcher->dispatch(
            new GenericEvent($channelCode, ['prefix' => $prefix, 'keep_channel' => $keepChannel]),
            self::RESET_EVENT,
        );
    }

    private function removeImportShopUser(string $shopEmail): void
    {
        if ('' === $shopEmail) {
            return;
        }

        /** @var ShopUserInterface|null $shopUser */
        $shopUser = $this->entityManager->createQueryBuilder()
            ->select('shopUser', 'customer')
            ->from(ShopUserInterface::class, 'shopUser')
            ->innerJoin('shopUser.customer', 'customer')
            ->andWhere('customer.email = :email')
            ->setParameter('email', $shopEmail)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        if (null === $shopUser) {
            return;
        }

        $customer = $shopUser->getCustomer();

        $this->entityManager->remove($shopUser);

        if ($customer instanceof CustomerInterface) {
            $this->entityManager->remove($customer);
        }
    }

    private function removeOrders(ChannelInterface $channel): void
    {
        $orders = $this->entityManager->createQueryBuilder()
            ->select('o')
            ->from(OrderInterface::class, 'o')
            ->andWhere('o.channel = :channel')
            ->setParameter('channel', $channel)
            ->getQuery()
            ->getResult()
        ;

        foreach ($orders as $order) {
            $this->entityManager->remove($order);
        }
    }

    private function removeProducts(ChannelInterface $channel, string $prefix): void
    {
        $products = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->distinct()
            ->from(ProductInterface::class, 'p')
            ->leftJoin('p.channels', 'channel')
            ->andWhere('channel = :channel OR p.code LIKE :like')
            ->setParameter('channel', $channel)
            ->setParameter('like', $prefix . '_%')
            ->getQuery()
            ->getResult()
        ;

        foreach ($products as $product) {
            $this->entityManager->remove($product);
        }
    }

    private function removeProductsByPrefix(string $prefix): void
    {
        $products = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(ProductInterface::class, 'p')
            ->andWhere('p.code LIKE :like')
            ->setParameter('like', $prefix . '_%')
            ->getQuery()
            ->getResult()
        ;

        foreach ($products as $product) {
            $this->entityManager->remove($product);
        }
    }

    private function removeOrdersWithProductPrefix(string $prefix): void
    {
        $orders = $this->entityManager->createQueryBuilder()
            ->select('o')
            ->distinct()
            ->from(OrderInterface::class, 'o')
            ->innerJoin('o.items', 'item')
            ->innerJoin('item.variant', 'variant')
            ->innerJoin('variant.product', 'product')
            ->andWhere('product.code LIKE :like')
            ->setParameter('like', $prefix . '_%')
            ->getQuery()
            ->getResult()
        ;

        foreach ($orders as $order) {
            $this->entityManager->remove($order);
        }
    }

    /**
     * Channels kept alive (e.g. WEB_STORE) may use an imported taxon as shop menu:
     * point them back to the default "category" root before the taxons go.
     */
    private function releaseMenuTaxons(string $prefix): void
    {
        $fallback = $this->entityManager->getRepository(TaxonInterface::class)->findOneBy(['code' => 'category']);

        /** @var ChannelInterface $channel */
        foreach ($this->channelRepository->findAll() as $channel) {
            $menuTaxonCode = $channel->getMenuTaxon()?->getCode();

            if (null !== $menuTaxonCode && str_starts_with($menuTaxonCode, $prefix . '_')) {
                $channel->setMenuTaxon($fallback);
            }
        }
    }

    private function detachPaymentAndShipping(ChannelInterface $channel): void
    {
        foreach ($this->paymentMethodRepository->findAll() as $method) {
            if ($method->hasChannel($channel)) {
                $method->removeChannel($channel);
            }
        }

        foreach ($this->shippingMethodRepository->findAll() as $method) {
            if ($method->hasChannel($channel)) {
                $method->removeChannel($channel);
            }
        }
    }

    private function removeTaxons(string $prefix): void
    {
        $taxons = $this->entityManager->createQueryBuilder()
            ->select('taxon')
            ->from(TaxonInterface::class, 'taxon')
            ->andWhere('taxon.code = :root OR taxon.code LIKE :like')
            ->setParameter('root', $prefix . '_category')
            ->setParameter('like', $prefix . '_%')
            ->addOrderBy('taxon.level', 'DESC')
            ->getQuery()
            ->getResult()
        ;

        foreach ($taxons as $taxon) {
            $this->entityManager->remove($taxon);
        }
    }
}
