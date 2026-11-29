<!-- doc-id: ca_data_processing_addendum version: v0.9-draft-2026-11-29 language: en-CA -->

# DentaTrak Canada Data Processing Addendum

**Document:** ca_data_processing_addendum v0.9-draft-2026-11-29 (English – Canada)
**Status:** DRAFT — pending owner review and counsel approval. Not for publication.

This Data Processing Addendum ("DPA") forms part of the DentaTrak Canada SaaS Customer Agreement between DentaTrak LLC ("DentaTrak") and the Customer identified at signup. It governs DentaTrak's processing of Personal Information (defined below) contained in Customer Data.

## 1. Roles and Purpose

1.1 Roles. Customer is the "organization" that determines the purposes and means of processing Personal Information in Customer Data, including Patient-Related Information. DentaTrak processes that Personal Information solely as a service provider acting on Customer's behalf and documented instructions. For purposes of provincial health-information statutes, the parties intend this DPA to also serve as: (a) the written "mandate or contract" required by section 18.3 of Québec's Act respecting the protection of personal information in the private sector ("Québec Private Sector Act"); (b) an "information manager agreement" under section 66 of Alberta's Health Information Act ("HIA") where Customer is an Alberta custodian; (c) the terms governing an "agent" or "information manager" relationship under Ontario's Personal Health Information Protection Act, 2004 ("PHIPA"), New Brunswick's Personal Health Information Privacy and Access Act ("PHIPAA"), and similar provincial statutes; and (d) the written agreement contemplated by section 17 of the Québec Private Sector Act for communication of personal information outside Québec, supplementing the privacy impact assessment Customer performs.

1.2 Scope. This DPA applies to Personal Information that DentaTrak processes in providing the Service: (a) Patient-Related Information entered by Customer or its users (patient names, dates of birth, gender, appointment and case details, notes, and attached files including images and intraoral scan files); (b) account and user information (names, email addresses, roles, and activity/audit records); and (c) Practice administrative data. DentaTrak does not determine the purposes for which Patient-Related Information is collected — Customer does.

1.3 Processing purpose. DentaTrak processes Personal Information only to provide, maintain, secure, and support the Service as described in the Agreement and this DPA: hosting case records and files; enabling authorized user, role, and permission management; enabling collaboration with External Collaborators invited by Customer; operating enabled integrations; delivering account, security, and support communications; maintaining audit and security logs; performing backups; and producing exports requested by Customer.

## 2. Customer Instructions and Permitted Processing

2.1 DentaTrak will process Personal Information only on Customer's documented instructions as given through the Agreement, the Service's configured features, and Customer's written requests, unless required otherwise by law. If a legal requirement compels processing beyond instructions, DentaTrak will inform Customer unless legally prohibited.

2.2 DentaTrak will not use Patient-Related Information for advertising, will not sell Personal Information, and will not use Customer Data to train third-party AI models. Product analytics tools operate on the Service's web application; Customer should not place Patient-Related Information in URL parameters or free-text fields not intended for it.

2.3 External Collaborator access is controlled by Customer. DentaTrak provides the invitation and permission mechanism; the Practice decides who is invited and what each invitee may access.

## 3. Confidentiality

3.1 DentaTrak restricts access to Personal Information to personnel and subprocessors who need it to provide the Service and who are bound by confidentiality obligations at least as protective as this DPA. Confidentiality obligations survive termination.

## 4. Safeguards

4.1 DentaTrak maintains administrative, technical, and physical safeguards appropriate to the sensitivity of Patient-Related Information, including: encryption of data in transit and at rest; access controls limiting who can view Practice data; authentication controls including available two-factor authentication; audit and access logging; and periodic review of security practices.

4.2 [OWNER INPUT REQUIRED: confirm additional verifiable controls to list — e.g., database-level encryption specifics, backup frequency/encryption, vulnerability management, penetration testing, employee access policies, incident response plan. Do not list controls DentaTrak cannot evidence.]

4.3 DentaTrak will not knowingly weaken safeguards during the term. Nothing in this DPA is a representation of any certification DentaTrak does not hold; DentaTrak does not currently represent holding SOC 2, ISO 27001, or similar certifications. [OWNER INPUT REQUIRED: confirm/certify or strike]

## 5. Subprocessors

5.1 Customer authorizes the subprocessors listed below, current as of this draft. DentaTrak will impose data-protection obligations on each consistent with this DPA and remains responsible for their performance.

| Subprocessor | Role | Location of processing |
|---|---|---|
| Google Cloud Platform (Google) | Application hosting, database (Cloud SQL), file storage (Cloud Storage), load balancing | United States (us-east1) |
| Stripe, Inc. | Subscription billing and payment processing | United States (Stripe's global infrastructure) |
| Resend | Transactional email delivery (account, security, support messages) | United States |
| OpenAI / Google (AI provider configured per environment) | "Ask DentaTrak" product-help feature — processes help questions, not intended for patient data | United States |
| Google Analytics / Google Tag Manager | Website/application usage analytics | United States |
| Microsoft Clarity | Website/application usage analytics | United States |
| Google (YouTube embeds, fonts/CDN delivery) | Marketing-site content delivery | United States / global CDN |
| jsdelivr CDN | Front-end library delivery for the web application | Global CDN |

[OWNER INPUT REQUIRED: confirm this list is complete — review every vendor that touches personal information, including support tooling, error monitoring, logging services, and any vendor used for email delivery beyond Resend]

5.2 Customer-enabled integrations (Open Dental, DS Core, Medit, Google Drive backup) run at Customer's direction: a Practice that connects a service sends that service the data the integration requires, and the Practice's own arrangements with that provider govern that processing.

5.3 Changes. DentaTrak will notify Customer of new or replacement subprocessors before they process Personal Information, with a reasonable opportunity to object; if the objection cannot be resolved, Customer may terminate under the Agreement.

5.4 Each subprocessor that itself engages sub-subprocessors (for example, Google's infrastructure providers) is bound by that provider's own terms, which DentaTrak has reviewed and accepts for the Service.

## 6. Location of Processing and Cross-Border Considerations

6.1 Customer Data is stored and processed in the United States (us-east1). Patient-Related Information is therefore located outside Canada and outside every Canadian province, and is subject to United States law, including lawful access requests by US government authorities. DentaTrak will: (a) notify Customer of any legal-process demand for Customer Data unless legally prohibited; (b) challenge overbroad demands where reasonably possible; and (c) disclose only what is legally required.

6.2 For Québec Customers, this section and the Québec Addendum form part of the written agreement contemplated by section 17 of the Québec Private Sector Act; the adequacy assessment remains Customer's responsibility as the party communicating the information outside Québec.

6.3 For Alberta Customers, this DPA includes the provisions required by the Health Information Regulation for information managers that store, use, or disclose health information outside Alberta (HIR s.8(4)), including this location disclosure, the safeguards in Section 4, and the obligations in Sections 2, 3, 7, 8, 9, and 11.

## 7. Breach Notification

7.1 DentaTrak will notify Customer without undue delay after becoming aware of a confirmed breach of security safeguards involving Personal Information processed for Customer, and will provide information reasonably needed for Customer to meet its own notification obligations, including (as known): the circumstances and cause, timing, categories and approximate volume of affected Personal Information and individuals, steps taken to mitigate, and a contact for questions.

7.2 Customer is responsible for assessing and making required notifications — to affected individuals and to regulators, including the federal Privacy Commissioner under PIPEDA's real-risk-of-significant-harm standard, provincial information and privacy commissioners where required (for example under Ontario PHIPA or Alberta HIA), and the Commission d'accès à l'information in Québec where the incident presents a risk of serious injury.

7.3 DentaTrak keeps a record of security incidents affecting Customer Data for at least 24 months, consistent with PIPEDA's record-keeping requirement, and will make Customer-relevant records available on request. [OWNER INPUT REQUIRED: confirm incident register exists operationally]

## 8. Individual Rights and Assessments

8.1 Taking into account the nature of the Service, DentaTrak will provide reasonable assistance so Customer can respond to requests from individuals exercising privacy rights (access, correction, withdrawal of consent, deletion, and, in Québec, portability in a structured, commonly used technological format), including by making available the Service's export and deletion features and responding to reasonable support requests. DentaTrak will not respond directly to an individual about Customer Data except on Customer's documented instruction or as required by law.

8.2 DentaTrak will provide reasonable information and cooperation for privacy impact assessments Customer conducts in connection with the Service, including assessments required under section 64 of Alberta's HIA and sections 3.3 and 17 of the Québec Private Sector Act.

## 9. Retention, Export, Return, and Deletion

9.1 DentaTrak retains Customer Data while the Practice Account is active and for the limited period afterward described in the Agreement.

9.2 Export. Customer may export Customer Data through the Service's export features during the term and for thirty (30) days after termination, or by contacting support.

9.3 Deletion and return. Following termination and the export window, DentaTrak will delete or return Customer Data at Customer's direction and thereafter delete it, within thirty (30) days, except where retention is required or permitted by law or needed for security. Residual copies in backups are deleted on the backup cycle and remain protected by this DPA until deletion. Complete erasure from all systems, backups, and logs is not always technically possible; retained data is limited to what is necessary for those purposes. [OWNER INPUT REQUIRED: confirm backup retention cycle and whether a hard deadline can be committed]

9.4 Section 9.3 satisfies, for Québec Customers, the s.18.3 requirement that the mandatary not keep personal information after expiry of the mandate, subject to the residual-backup limitation disclosed above.

## 10. Audit and Evidence Cooperation

10.1 On written request, no more than once per year unless an incident reasonably requires more, DentaTrak will provide information demonstrating its compliance with this DPA — which may include written responses to security questionnaires, descriptions of safeguards, and summaries of relevant policies. [OWNER INPUT REQUIRED: confirm acceptable audit scope — e.g., third-party reports if any exist, remote interviews, on-site inspection limits]

10.2 For Québec Customers, this section implements the mandatary's obligation under s.18.3 to allow the person in charge of the protection of personal information to conduct verifications relating to confidentiality requirements.

## 11. Responsibility Between the Parties

11.1 Customer remains responsible for the lawfulness of its collection and use of Personal Information, for its privacy notices and consents, and for determining that the Service and its US hosting meet its obligations — including any required privacy impact assessment before adopting the Service.

11.2 DentaTrak is liable for breaches of this DPA in accordance with the Agreement's liability terms. DentaTrak is not liable for obligations that belong to Customer, including the content of Customer's own privacy notices and the adequacy determination for cross-border communication.

## 12. Term

12.1 This DPA takes effect on acceptance of the Agreement and continues for the Service term plus any post-termination period needed to complete deletion under Section 9.
