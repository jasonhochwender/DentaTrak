<!-- doc-id: ca_data_processing_addendum version: v0.9-draft-2026-11-29 language: fr-CA translation-status: machine-draft-requires-review -->

# Avenant de traitement des données DentaTrak Canada

**Document :** ca_data_processing_addendum v0.9-draft-2026-11-29 (français – Canada)
**Statut :** ÉBAUCHE — traduction de travail non révisée. Révision par un traducteur juridique qualifié et approbation par un conseiller juridique requises avant tout usage.

Le présent avenant de traitement des données (« Avenant de traitement ») fait partie de la Convention de services DentaTrak Canada conclue entre DentaTrak LLC (« DentaTrak ») et le Client identifié lors de l'inscription. Il régit le traitement par DentaTrak des renseignements personnels (définis ci-dessous) contenus dans les Données du Client.

## 1. Rôles et objet

1.1 Rôles. Le Client est « l'entreprise » qui détermine les fins et les moyens du traitement des renseignements personnels contenus dans les Données du Client, incluant les Renseignements relatifs aux patients. DentaTrak traite ces renseignements personnels uniquement comme fournisseur de services agissant pour le compte du Client et selon ses instructions documentées. Aux fins des lois provinciales sur les renseignements de santé, les parties entendent que le présent avenant serve également : a) de « mandat ou contrat » écrit exigé par l'article 18.3 de la Loi sur la protection des renseignements personnels dans le secteur privé du Québec (« Loi du secteur privé du Québec »); b) d'« information manager agreement » au sens de l'article 66 de la Health Information Act de l'Alberta (« HIA ») lorsque le Client est un depositaire (custodian) albertain; c) de convention régissant la relation d'« agent » ou de « gestionnaire de l'information » sous la Personal Health Information Protection Act, 2004 de l'Ontario (« PHIPA »), la Personal Health Information Privacy and Access Act du Nouveau-Brunswick (« PHIPAA ») et les lois provinciales analogues; et d) de convention écrite visée par l'article 17 de la Loi du secteur privé du Québec pour la communication de renseignements personnels hors du Québec, en complément de l'évaluation des facteurs relatifs à la vie privée réalisée par le Client.

1.2 Portée. Le présent avenant s'applique aux renseignements personnels que DentaTrak traite dans le cadre du Service : a) les Renseignements relatifs aux patients saisis par le Client ou ses utilisateurs (noms des patients, dates de naissance, genre, détails de rendez-vous et de cas, notes et fichiers joints incluant images et scans intra-oraux); b) les renseignements de compte et d'utilisateur (noms, adresses courriel, rôles et registres d'activité/d'audit); et c) les données administratives du Cabinet. DentaTrak ne détermine pas les fins pour lesquelles les Renseignements relatifs aux patients sont collectés — c'est le Client qui le fait.

1.3 Finalité du traitement. DentaTrak ne traite les renseignements personnels que pour fournir, maintenir, sécuriser et soutenir le Service décrit dans la Convention et le présent avenant : hébergement des dossiers de cas et des fichiers; gestion des utilisateurs, rôles et permissions autorisés; collaboration avec les Collaborateurs externes invités par le Client; fonctionnement des intégrations activées; envoi des communications de compte, de sécurité et de soutien; tenue des registres d'audit et de sécurité; sauvegardes; et production des exportations demandées par le Client.

## 2. Instructions du Client et traitement permis

2.1 DentaTrak ne traitera les renseignements personnels que selon les instructions documentées du Client données par la Convention, les fonctions configurées du Service et les demandes écrites du Client, sauf exigence contraire de la loi. Si une exigence légale impose un traitement au-delà des instructions, DentaTrak en informera le Client, sauf interdiction légale.

2.2 DentaTrak n'utilisera pas les Renseignements relatifs aux patients à des fins publicitaires, ne vendra pas les renseignements personnels et n'utilisera pas les Données du Client pour entraîner des modèles d'IA de tiers. Les outils d'analyse d'utilisation fonctionnent sur l'application Web du Service; le Client ne doit pas placer de Renseignements relatifs aux patients dans les paramètres d'URL ou dans des champs de texte libre non prévus à cette fin.

2.3 L'accès des Collaborateurs externes est contrôlé par le Client. DentaTrak fournit le mécanisme d'invitation et de permissions; le Cabinet décide qui est invité et ce à quoi chaque invité peut accéder.

## 3. Confidentialité

3.1 DentaTrak limite l'accès aux renseignements personnels au personnel et aux sous-traitants qui en ont besoin pour fournir le Service et qui sont liés par des obligations de confidentialité au moins aussi protectrices que le présent avenant. Les obligations de confidentialité survivent à la résiliation.

## 4. Mesures de protection

4.1 DentaTrak maintient des mesures de protection administratives, techniques et physiques adaptées à la sensibilité des Renseignements relatifs aux patients, incluant : le chiffrement des données en transit et au repos; des contrôles d'accès limitant qui peut consulter les données du Cabinet; des contrôles d'authentification incluant l'authentification à deux facteurs offerte; la journalisation des accès et de l'audit; et la revue périodique des pratiques de sécurité.

4.2 [CHAMP REQUIS DU PROPRIÉTAIRE : confirmer les contrôles supplémentaires vérifiables à énumérer — p. ex. précisions sur le chiffrement des bases de données, fréquence/chiffrement des sauvegardes, gestion des vulnérabilités, tests d'intrusion, politiques d'accès des employés, plan d'intervention en cas d'incident. Ne pas énumérer de contrôles que DentaTrak ne peut démontrer.]

4.3 DentaTrak n'affaiblira pas sciemment les mesures de protection pendant la durée de la Convention. Rien dans le présent avenant ne constitue une déclaration de certification que DentaTrak ne détient pas; DentaTrak ne déclare actuellement pas détenir de certification SOC 2, ISO 27001 ou équivalente. [CHAMP REQUIS DU PROPRIÉTAIRE : confirmer/attester ou supprimer]

## 5. Sous-traitants

5.1 Le Client autorise les sous-traitants énumérés ci-dessous, à jour au moment de la présente ébauche. DentaTrak imposera à chacun des obligations de protection des données conformes au présent avenant et demeure responsable de leur exécution.

| Sous-traitant | Rôle | Lieu de traitement |
|---|---|---|
| Google Cloud Platform (Google) | Hébergement de l'application, base de données (Cloud SQL), stockage de fichiers (Cloud Storage), répartition de charge | États-Unis (us-east1) |
| Stripe, Inc. | Facturation et traitement des paiements de l'abonnement | États-Unis (infrastructure mondiale de Stripe) |
| Resend | Envoi des courriels transactionnels (compte, sécurité, soutien) | États-Unis |
| OpenAI / Google (fournisseur d'IA selon l'environnement) | Fonction d'aide « Ask DentaTrak » — traite les questions d'aide, non destinée aux données de patients | États-Unis |
| Google Analytics / Google Tag Manager | Analyse d'utilisation du site et de l'application | États-Unis |
| Microsoft Clarity | Analyse d'utilisation du site et de l'application | États-Unis |
| Google (contenus YouTube, polices/CDN) | Diffusion de contenu du site marketing | États-Unis / CDN mondial |
| CDN jsdelivr | Livraison des bibliothèques front-end de l'application Web | CDN mondial |

[CHAMP REQUIS DU PROPRIÉTAIRE : confirmer que cette liste est complète — vérifier chaque fournisseur qui touche des renseignements personnels, incluant outils de soutien, surveillance d'erreurs, services de journalisation et tout fournisseur de courriel autre que Resend]

5.2 Les intégrations activées par le Client (Open Dental, DS Core, Medit, sauvegarde Google Drive) fonctionnent selon ses instructions : un Cabinet qui connecte un service envoie à ce service les données que l'intégration exige, et les ententes propres du Cabinet avec ce fournisseur régissent ce traitement.

5.3 Changements. DentaTrak avisera le Client de tout sous-traitant nouveau ou remplaçant avant qu'il ne traite des renseignements personnels, avec une possibilité raisonnable d'objection; si l'objection ne peut être résolue, le Client peut résilier conformément à la Convention.

5.4 Chaque sous-traitant qui engage lui-même des sous-traitants secondaires (par exemple les fournisseurs d'infrastructure de Google) est lié par les conditions propres à ce fournisseur, que DentaTrak a examinées et acceptées pour le Service.

## 6. Lieu de traitement et considérations transfrontalières

6.1 Les Données du Client sont stockées et traitées aux États-Unis (us-east1). Les Renseignements relatifs aux patients se trouvent donc hors du Canada et hors de toute province canadienne et sont assujettis au droit américain, incluant les demandes d'accès légitimes des autorités gouvernementales américaines. DentaTrak : a) avisera le Client de toute demande judiciaire visant les Données du Client, sauf interdiction légale; b) contestera les demandes excessivement larges lorsque raisonnablement possible; et c) ne divulguera que ce que la loi exige.

6.2 Pour les Clients du Québec, le présent article et l'avenant pour le Québec font partie de la convention écrite visée par l'article 17 de la Loi du secteur privé du Québec; l'évaluation de la protection adéquate demeure la responsabilité du Client en tant que partie qui communique les renseignements hors du Québec.

6.3 Pour les Clients de l'Alberta, le présent avenant comprend les dispositions exigées par le Health Information Regulation pour les gestionnaires de l'information qui stockent, utilisent ou communiquent des renseignements de santé hors de l'Alberta (HIR, art. 8(4)), incluant la présente mention de localisation, les mesures de protection de l'article 4 et les obligations des articles 2, 3, 7, 8, 9 et 11.

## 7. Avis d'incident

7.1 DentaTrak avisera le Client sans délai indu après avoir pris connaissance d'une atteinte confirmée aux mesures de sécurité touchant des renseignements personnels traités pour le Client, et fournira les informations raisonnablement nécessaires pour permettre au Client de s'acquitter de ses propres obligations de notification, incluant (selon ce qui est connu) : les circonstances et la cause, la période, les catégories et le volume approximatif de renseignements personnels et de personnes touchés, les mesures d'atténuation prises et un contact pour les questions.

7.2 Le Client est responsable d'évaluer et d'effectuer les notifications requises — aux personnes touchées et aux organismes de réglementation, notamment le Commissariat à la protection de la vie privée fédéral selon la norme du risque réel de préjudice grave de la LPRPDE, les commissaires provinciaux à l'information et à la protection de la vie privée lorsque requis (par exemple sous la PHIPA de l'Ontario ou la HIA de l'Alberta) et la Commission d'accès à l'information du Québec lorsque l'incident présente un risque de préjudice sérieux.

7.3 DentaTrak conserve un registre des incidents de sécurité touchant les Données du Client pendant au moins 24 mois, conformément à l'exigence de tenue de registres de la LPRPDE, et mettra à la disposition du Client sur demande les registres qui le concernent. [CHAMP REQUIS DU PROPRIÉTAIRE : confirmer l'existence opérationnelle d'un registre d'incidents]

## 8. Droits des personnes et évaluations

8.1 Compte tenu de la nature du Service, DentaTrak fournira une aide raisonnable pour permettre au Client de répondre aux demandes des personnes exerçant leurs droits en matière de vie privée (accès, rectification, retrait du consentement, suppression et, au Québec, portabilité dans un format technologique structuré et couramment utilisé), notamment en mettant à disposition les fonctions d'exportation et de suppression du Service et en répondant aux demandes de soutien raisonnables. DentaTrak ne répondra pas directement à une personne au sujet des Données du Client sauf instruction documentée du Client ou exigence légale.

8.2 DentaTrak fournira les informations et la coopération raisonnables pour les évaluations des facteurs relatifs à la vie privée que le Client réalise en lien avec le Service, incluant les évaluations exigées par l'article 64 de la HIA de l'Alberta et les articles 3.3 et 17 de la Loi du secteur privé du Québec.

## 9. Conservation, exportation, retour et suppression

9.1 DentaTrak conserve les Données du Client tant que l'espace de cabinet est actif et pendant la période limitée subséquente décrite dans la Convention.

9.2 Exportation. Le Client peut exporter ses Données au moyen des fonctions d'exportation du Service pendant la durée de la Convention et pendant trente (30) jours après la résiliation, ou en contactant le soutien.

9.3 Suppression et retour. Après la résiliation et la période d'exportation, DentaTrak supprimera ou retournera les Données du Client selon les instructions du Client puis les supprimera dans un délai de trente (30) jours, sauf si la conservation est exigée ou permise par la loi ou nécessaire à la sécurité. Les copies résiduelles dans les sauvegardes sont supprimées selon le cycle de sauvegarde et demeurent protégées par le présent avenant jusqu'à leur suppression. L'effacement complet de tous les systèmes, sauvegardes et journaux n'est pas toujours techniquement possible; les données conservées sont limitées au nécessaire à ces fins. [CHAMP REQUIS DU PROPRIÉTAIRE : confirmer le cycle de conservation des sauvegardes et si un délai ferme peut être promis]

9.4 L'article 9.3 satisfait, pour les Clients du Québec, à l'exigence de l'article 18.3 selon laquelle le mandataire ne doit pas conserver les renseignements personnels après l'expiration du mandat, sous réserve de la limite relative aux sauvegardes résiduelles indiquée ci-dessus.

## 10. Audit et coopération probante

10.1 Sur demande écrite, au plus une fois par année sauf si un incident l'exige raisonnablement, DentaTrak fournira des informations démontrant son respect du présent avenant — pouvant inclure des réponses écrites aux questionnaires de sécurité, des descriptions des mesures de protection et des résumés des politiques pertinentes. [CHAMP REQUIS DU PROPRIÉTAIRE : confirmer la portée d'audit acceptable — p. ex. rapports de tiers existants, entretiens à distance, limites d'inspection sur place]

10.2 Pour les Clients du Québec, le présent article met en œuvre l'obligation du mandataire prévue à l'article 18.3 de permettre au responsable de la protection des renseignements personnels d'effectuer des vérifications relatives aux exigences de confidentialité.

## 11. Répartition des responsabilités

11.1 Le Client demeure responsable de la licéité de sa collecte et de son utilisation des renseignements personnels, de ses avis de confidentialité et de ses consentements, ainsi que de déterminer que le Service et son hébergement américain satisfont à ses obligations — incluant toute évaluation des facteurs relatifs à la vie privée requise avant l'adoption du Service.

11.2 DentaTrak est responsable des manquements au présent avenant conformément aux modalités de responsabilité de la Convention. DentaTrak n'est pas responsable des obligations qui appartiennent au Client, incluant le contenu des propres avis de confidentialité du Client et la détermination de la protection adéquate pour la communication transfrontalière.

## 12. Durée

12.1 Le présent avenant prend effet à l'acceptation de la Convention et demeure en vigueur pendant la durée du Service plus toute période postérieure nécessaire pour compléter la suppression prévue à l'article 9.
