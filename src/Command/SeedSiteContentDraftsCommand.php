<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\SiteContentBlock;
use App\Entity\SiteContentBlockType;
use App\Entity\SitePage;
use App\Entity\SitePageSlug;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:site-content:seed-drafts',
    description: 'Crée les brouillons éditoriaux initiaux du site sans publier de contenu.',
)]
final class SeedSiteContentDraftsCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pages = [
            SitePageSlug::HOME->value => [
                'title' => 'Transito — Réservez votre place de bus au Congo',
                'metaTitle' => 'Transito — Réservez votre place de bus au Congo',
                'metaDescription' => 'Réservez votre place de bus interurbain au Congo-Brazzaville. Paiement Mobile Money, billet QR, annulation depuis l’application.',
                'blocks' => [
                    ['home-hero', SiteContentBlockType::HERO, [
                        'title' => 'Réservez votre place avant d’arriver à la gare.',
                        'description' => 'Transito vous permet de réserver à l’avance votre billet de bus entre les villes du Congo. Choisissez votre siège, payez en Mobile Money, présentez votre QR code.',
                        'ctaLabel' => 'Télécharger l’app',
                        'imageUrl' => 'https://images.pexels.com/photos/27855577/pexels-photo-27855577.jpeg?auto=compress&cs=tinysrgb&w=1200',
                        'imageAlt' => 'Voyageuse souriante avec un sac devant un bus interurbain',
                    ]],
                    ['home-destinations', SiteContentBlockType::TEXT, [
                        'title' => 'Où voulez-vous aller ?',
                        'body' => 'Choisissez une destination pour voir les trajets disponibles.',
                    ]],
                    ['home-steps', SiteContentBlockType::STEPS, [
                        'title' => 'Comment ça marche',
                        'items' => [
                            ['title' => 'Choisissez votre trajet', 'description' => 'Ville de départ, ville d’arrivée, date. Transito affiche les bus disponibles des agences partenaires, avec les horaires et les catégories Standard ou VIP.'],
                            ['title' => 'Choisissez votre siège et payez en Mobile Money', 'description' => 'Sélectionnez votre place sur le plan du bus. Payez avec MTN MoMo ou Airtel Money. Ajoutez des bagages si vous le souhaitez.'],
                            ['title' => 'Présentez votre QR code à l’embarquement', 'description' => 'À l’embarquement, présentez votre billet numérique avec son QR code. L’agent de l’agence le scanne, et vous montez à votre place.'],
                        ],
                    ]],
                    ['home-features', SiteContentBlockType::FEATURES, [
                        'title' => 'Voyagez avec Transito.',
                        'items' => [
                            ['title' => 'Choisissez votre siège.', 'description' => 'Le plan du bus s’affiche dans l’application. Les sièges occupés sont grisés, les libres sont sélectionnables. Vous savez exactement où vous allez vous asseoir. Plus besoin d’arriver en avance pour choisir une bonne place.'],
                            ['title' => 'Payez avec MTN MoMo ou Airtel Money.', 'description' => 'Pas besoin d’espèces ni de compte bancaire. Le paiement s’effectue directement depuis l’application avec votre compte Mobile Money. La confirmation est immédiate et votre billet est généré tout de suite.'],
                            ['title' => 'Un billet QR, annulation et reprogrammation dans l’application.', 'description' => 'Votre programme change ? Annulez ou reprogrammez votre billet depuis l’application. Le remboursement s’effectue sur votre compte Mobile Money. Votre billet numérique reste disponible, avec son QR code, téléchargeable en PDF à tout moment.'],
                        ],
                    ]],
                    ['home-final-callout', SiteContentBlockType::TEXT, [
                        'title' => 'Votre prochain voyage commence ici.',
                        'body' => 'Téléchargez Transito et réservez votre place dès aujourd’hui. Google Play : À FOURNIR. App Store : À FOURNIR.',
                    ]],
                ],
            ],
            SitePageSlug::AGENCES->value => [
                'title' => 'Agences partenaires — Transito',
                'metaTitle' => 'Agences partenaires — Transito',
                'metaDescription' => 'Gérez vos trajets de bus, remplissez vos bus et contrôlez l’embarquement au QR code avec Transito.',
                'blocks' => [
                    ['agences-hero', SiteContentBlockType::HERO, [
                        'title' => 'Remplissez vos bus. Gérez vos départs au même endroit.',
                        'imageUrl' => 'https://images.pexels.com/photos/5043918/pexels-photo-5043918.jpeg?auto=compress&cs=tinysrgb&w=1600',
                        'imageAlt' => 'Bus interurbain sur une route au Congo',
                    ]],
                    ['agences-features', SiteContentBlockType::FEATURES, [
                        'title' => 'Un seul outil pour toute votre agence.',
                        'items' => [
                            ['title' => 'Publiez vos trajets', 'description' => 'Créez vos lignes, vos horaires et vos tarifs. Les voyageurs voient vos bus disponibles en temps réel dans l’application.'],
                            ['title' => 'Gérez votre flotte, votre personnel et vos points d’embarquement', 'description' => 'Affectez vos bus et vos chauffeurs à chaque départ. Définissez les gares et points de montée pour chaque ligne.'],
                            ['title' => 'Manifeste des passagers', 'description' => 'Avant chaque départ, le manifeste est généré automatiquement : noms, sièges, bagages. Plus de papier à distribuer.'],
                            ['title' => 'Contrôle d’embarquement par scan QR', 'description' => 'Vos agents scannent le QR code de chaque voyageur à l’embarquement. Le statut se met à jour en direct dans le manifeste.'],
                            ['title' => 'Suivi des paiements et demandes de retrait', 'description' => 'Consultez vos revenus, l’historique des transactions et demandez des retraits vers votre compte Mobile Money.'],
                        ],
                    ]],
                    ['agences-steps', SiteContentBlockType::STEPS, [
                        'title' => 'Comment rejoindre Transito.',
                        'items' => [
                            ['title' => 'Envoyez votre dossier', 'description' => 'Remplissez le formulaire ci-dessous avec les informations de votre agence. Plus le dossier est complet, plus l’examen est rapide.'],
                            ['title' => 'Examen par l’équipe Transito', 'description' => 'Nous étudions votre demande et vérifions les informations de votre agence. Délai d’examen : À FOURNIR.'],
                            ['title' => 'Activation de votre compte agence', 'description' => 'Une fois votre dossier validé, nous activons votre espace partenaire et vous accompagnons dans la publication de vos premiers trajets.'],
                        ],
                    ]],
                    ['agences-application-intro', SiteContentBlockType::TEXT, [
                        'title' => 'Décrivez-nous votre agence.',
                        'body' => 'Remplissez ce formulaire. Plus il est complet, plus l’examen est rapide.',
                    ]],
                ],
            ],
            SitePageSlug::CONTACT->value => [
                'title' => 'Contact — Transito',
                'metaTitle' => 'Contact — Transito',
                'metaDescription' => 'Contactez l’équipe Transito. Email, téléphone, WhatsApp, formulaire de message.',
                'blocks' => [
                    ['contact-hero', SiteContentBlockType::HERO, [
                        'title' => 'Une question ? Parlons-en.',
                        'description' => 'Une question, un retour, une demande pour devenir partenaire ? Voici comment nous joindre.',
                        'imageUrl' => 'https://images.pexels.com/photos/8867208/pexels-photo-8867208.jpeg?auto=compress&cs=tinysrgb&w=1600',
                        'imageAlt' => 'Personne qui accueille des clients au téléphone dans un bureau',
                    ]],
                    ['contact-coordinates', SiteContentBlockType::TEXT, [
                        'title' => 'Coordonnées',
                        'body' => 'Téléphone : À FOURNIR' . "\n" . 'WhatsApp : À FOURNIR' . "\n" . 'Email : À FOURNIR' . "\n" . 'Ville : Brazzaville, Congo' . "\n\n" . 'Nom du bureau : Transito' . "\n" . 'Adresse : À FOURNIR' . "\n" . 'Horaires : À FOURNIR',
                    ]],
                    ['contact-form-intro', SiteContentBlockType::TEXT, [
                        'title' => 'Écrivez-nous',
                        'body' => 'Remplissez ce formulaire, nous vous répondons par email. Finalité et durée de conservation des données : À FOURNIR avant publication.',
                    ]],
                ],
            ],
            SitePageSlug::CONFIDENTIALITE->value => [
                'title' => 'Politique de confidentialité',
                'metaTitle' => 'Politique de confidentialité — Transito',
                'metaDescription' => 'Politique de confidentialité de Transito — version provisoire à compléter.',
                'blocks' => [
                    ['confidentialite-hero', SiteContentBlockType::HERO, [
                        'title' => 'Politique de confidentialité.',
                    ]],
                    ['confidentialite-body', SiteContentBlockType::TEXT, [
                        'title' => 'Texte provisoire, à remplacer par la politique officielle.',
                        'body' => "1. Responsable du traitement\nLe responsable du traitement des données est Transito, dont le siège est à Brazzaville, Congo. Adresse complète et contact du délégué à la protection des données : À FOURNIR.\n\n2. Données collectées\nLors de la création d’un compte et de la réservation d’un trajet, Transito collecte : votre nom, votre numéro de téléphone, votre adresse email, les informations de vos voyageurs (si vous réservez pour un proche), et les détails de vos transactions (paiements Mobile Money, historique des billets). Informations complémentaires : À FOURNIR.\n\n3. Finalités du traitement\nVos données sont utilisées pour : permettre la réservation et l’embarquement, générer vos billets et manifestes, traiter les paiements et remboursements, vous envoyer des notifications de voyage, et améliorer le service. Informations complémentaires : À FOURNIR.\n\n4. Conservation des données\nVos données sont conservées pendant la durée nécessaire à la fourniture du service, puis archivées selon les obligations légales applicables au Congo. Durée de conservation par catégorie de données : À FOURNIR.\n\n5. Partage avec les agences\nLes informations nécessaires à l’embarquement (nom du voyageur, siège, QR code) sont transmises à l’agence de transport concernée. Vos données de paiement ne sont pas partagées avec les agences. Informations complémentaires : À FOURNIR.\n\n6. Vos droits\nVous disposez d’un droit d’accès, de rectification et de suppression de vos données personnelles. Pour exercer ces droits, écrivez à contact@transito.cg. Informations complémentaires : À FOURNIR.\n\n7. Sécurité\nTransito met en œuvre des mesures techniques et organisationnelles pour protéger vos données contre tout accès non autorisé. Informations complémentaires : À FOURNIR.\n\nDernière mise à jour : À FOURNIR. Ce document est provisoire et sera remplacé par la version définitive.",
                    ]],
                ],
            ],
        ];

        $createdPages = 0;
        foreach ($pages as $slug => $definition) {
            $pageSlug = SitePageSlug::from($slug);
            if ($this->entityManager->getRepository(SitePage::class)->findOneBy(['slug' => $pageSlug]) instanceof SitePage) {
                continue;
            }
            $page = new SitePage($pageSlug, $definition['title']);
            $page->setMetaTitle($definition['metaTitle'])->setMetaDescription($definition['metaDescription']);
            $this->entityManager->persist($page);
            foreach ($definition['blocks'] as $position => [$key, $type, $payload]) {
                $block = new SiteContentBlock($page, $key, $type, $payload);
                $block->setPosition($position);
                $this->entityManager->persist($block);
            }
            $createdPages++;
        }

        $this->entityManager->flush();
        $output->writeln(sprintf('%d page(s) brouillon(s) créée(s). Aucune page ni bloc n’a été publié.', $createdPages));
        $output->writeln('Les paramètres de contact, horaires, liens d’application et réseaux restent non initialisés tant que leurs valeurs ne sont pas validées.');
        return Command::SUCCESS;
    }
}
