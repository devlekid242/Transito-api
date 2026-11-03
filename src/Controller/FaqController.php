<?php

namespace App\Controller;

use App\Entity\FAQ;
use App\Entity\FAQAudience;
use App\Repository\FAQRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Public, read-only FAQ API used by Client/Agent/Partner applications. */
#[Route('/api/faqs')]
final class FaqController extends AbstractController
{
    public function __construct(private FAQRepository $repository) {}

    #[Route('', name: 'api_public_faqs', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $category = trim((string) $request->query->get('category', ''));
        $search = trim((string) $request->query->get('search', ''));
        $audienceInput = $request->query->get('audience');
        $limit = max(1, min(100, $request->query->getInt('limit', 50)));
        $offset = max(0, $request->query->getInt('offset', 0));

        $audience = null;
        if ($audienceInput !== null) {
            $audience = is_string($audienceInput) ? FAQAudience::tryFrom($audienceInput) : null;
            if ($audience === null) {
                return $this->json([
                    'success' => false,
                    'errors' => ['audience' => ['Le public demandé est invalide.']],
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $qb = $this->repository->createQueryBuilder('f')
            ->andWhere('f.isActive = :active')
            ->setParameter('active', true)
            ->orderBy('f.audience', 'ASC')
            ->addOrderBy('f.category', 'ASC')
            ->addOrderBy('f.orderPriority', 'ASC')
            ->addOrderBy('f.id', 'ASC');

        if ($audience === FAQAudience::TRAVELER || $audience === FAQAudience::AGENCY) {
            $qb->andWhere('f.audience IN (:audiences)')
                ->setParameter('audiences', [$audience->value, FAQAudience::ALL->value]);
        } elseif ($audience === FAQAudience::ALL) {
            $qb->andWhere('f.audience = :audience')
                ->setParameter('audience', FAQAudience::ALL->value);
        }

        if ($category !== '') {
            $qb->andWhere('f.category = :category')->setParameter('category', $category);
        }

        if ($search !== '') {
            $qb->andWhere('(LOWER(f.question) LIKE LOWER(:search) OR LOWER(f.answer) LIKE LOWER(:search))')
                ->setParameter('search', '%' . $search . '%');
        }

        $faqs = $qb->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult();

        $data = array_map(static fn (FAQ $faq) => [
            'id' => $faq->getId(),
            'question' => $faq->getQuestion(),
            'answer' => $faq->getAnswer(),
            'category' => $faq->getCategory(),
            'audience' => $faq->getAudience()->value,
            'orderPriority' => $faq->getOrderPriority(),
        ], $faqs);

        $response = $this->json([
            'data' => $data,
            'limit' => $limit,
            'offset' => $offset,
            'count' => count($data),
        ]);
        $response->setPublic()->setMaxAge(60);
        $response->setEtag(hash('sha256', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }
}
