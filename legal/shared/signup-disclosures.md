# Signup disclosures and checkbox text (CA / MX / US)

**Status:** DRAFT v0.9 (2026-11-29) — pending owner review. French texts are working
drafts requiring professional legal-translation review before Quebec use.

Design rules implemented by these texts:

- Contract acceptance and privacy consent are **separate checkboxes** — never one
  blanket click — because Mexico requires an express, separate consent for the
  aviso de privacidad and for sensitive data, and Quebec expects consent that is
  manifest, free, informed, and specific.
- Non-US signups never see or accept the US HIPAA BAA. Each country shows only
  its own package.
- The person must confirm or change the practice country before submitting;
  the country determines which package is rendered.

## Canada — English (en-CA)

Shown above the signature block on the practice-setup form when country = CA
(any province/territory except Quebec):

> **Your practice's agreement documents**
>
> Review the three documents that apply to your Canadian practice before
> accepting:
> - DentaTrak Canada SaaS Customer Agreement
> - DentaTrak Canada Data Processing Addendum
> - DentaTrak Privacy Notice — Canada
>
> Your practice's data, including patient-related information, is hosted in the
> United States and is subject to US law. Your practice is responsible for any
> privacy impact assessment and patient notices/consents required under your
> province's privacy and health-information laws before entering real patient
> cases.

Checkbox 1 — contract acceptance (required):

> ☐ **I am authorized to bind the practice**, and on its behalf I accept the
> DentaTrak Canada SaaS Customer Agreement and the Canada Data Processing
> Addendum identified above.

Checkbox 2 — privacy notice acknowledgment (required):

> ☐ I acknowledge that I have read the DentaTrak Privacy Notice — Canada,
> including that personal information is hosted and processed in the United
> States and may be accessible under US law.

Alberta note (province = AB), shown under the documents:

> As an Alberta custodian under the Health Information Act, your practice must
> prepare and submit a privacy impact assessment (HIA s.64) before implementing
> this service. The Data Processing Addendum is designed to serve as the
> information manager agreement under HIA s.66.

## Canada — Quebec (fr-CA / en-CA)

Quebec practices currently see the early-access path, not this text — see
`agreement-selection-table.md`. When the French package is finalized and enabled
(`AGREEMENT_CA_QC_*`), the Quebec form shows, above the signature block:

> **Documents contractuels de votre cabinet**
>
> Veuillez prendre connaissance des documents applicables à votre cabinet du
> Québec avant d'accepter :
> - Convention de services DentaTrak Canada (version française remise en premier)
> - Avenant de traitement des données DentaTrak Canada
> - Avenant pour le Québec
> - Politique de confidentialité DentaTrak — Canada
>
> Les données de votre cabinet, incluant les renseignements relatifs aux
> patients, seront hébergées aux États-Unis et assujetties au droit américain.
> Conformément à l'article 17 de la Loi sur la protection des renseignements
> personnels dans le secteur privé, votre cabinet doit réaliser une évaluation
> des facteurs relatifs à la vie privée avant de communiquer des renseignements
> hors du Québec.

Checkbox 1 — acceptation du contrat (obligatoire) :

> ☐ **Je suis autorisé(e) à lier le cabinet**, et j'accepte en son nom la
> Convention de services et l'avenant de traitement des données identifiés
> ci-dessus, dans leur version française.

Checkbox 2 — consentement à l'avis de confidentialité (obligatoire) :

> ☐ Je déclare avoir pris connaissance de la politique de confidentialité
> DentaTrak — Canada, y compris le fait que les renseignements personnels sont
> hébergés et traités aux États-Unis et peuvent être accessibles en vertu du
> droit américain.

Checkbox 3 — choix de langue (facultative, enregistrée) :

> ☐ Après réception de la version française des documents, je souhaite
> expressément être lié(e) par leur version anglaise. /
> After receiving the French version, I expressly wish to be bound by the
> English version.

Quebec additionally collects the practice's **designated person in charge of
the protection of personal information** (name, title, email) in the form —
required by the s.18.3 notification clause of the Quebec Addendum.

## Mexico — Spanish (es-MX)

Shown when country = MX, above the signature block:

> **Documentos contractuales de su consultorio**
>
> Revise los documentos aplicables a su consultorio en México antes de
> aceptar:
> - Contrato de Prestación de Servicios DentaTrak — México
> - Convenio para el Tratamiento de Datos Personales por Cuenta del Responsable
> - Aviso de Privacidad Integral — DentaTrak
>
> Los datos de su consultorio, incluidos los datos personales de pacientes, se
> hospedan y tratan en los Estados Unidos y están sujetos al derecho
> estadounidense. Su consultorio, como Responsable, es quien recaba los
> consentimientos de sus pacientes conforme a su propio aviso de privacidad.

Checkbox 1 — aceptación del contrato (obligatoria):

> ☐ **Tengo facultades para obligar al consultorio**, y acepto en su nombre el
> Contrato de Prestación de Servicios DentaTrak — México y el Convenio para el
> Tratamiento de Datos Personales por Cuenta del Responsable.

Checkbox 2 — consentimiento del aviso de privacidad (obligatoria; consent
separate from contract acceptance):

> ☐ He leído y consiento el Aviso de Privacidad Integral de DentaTrak,
> incluidas las finalidades que requieren mi consentimiento, la cláusula de
> transferencias, y el tratamiento de mis datos personales conforme a él.

Checkbox 3 — declaración sobre datos sensibles de pacientes (obligatoria):

> ☐ Declaro que mi consultorio, como Responsable, cuenta con el consentimiento
> expreso y por escrito de sus pacientes para el tratamiento de sus datos
> personales sensibles conforme al artículo 8 de la Ley Federal de Protección
> de Datos Personales en Posesión de los Particulares, en los casos en que
> dicho consentimiento sea requerido.

## United States — English (en-US)

Unchanged. The US path shows the existing HIPAA Business Associate Agreement
and the single "authorized to bind" checkbox already in production. No US
element is reused for CA or MX.
