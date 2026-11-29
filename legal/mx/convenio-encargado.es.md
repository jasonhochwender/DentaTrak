<!-- doc-id: mx_convenio_encargado version: v0.9-draft-2026-11-29 language: es-MX -->

# Convenio para el Tratamiento de Datos Personales por Cuenta del Responsable — México

**Documento:** mx_convenio_encargado v0.9-draft-2026-11-29 (español – México)
**Estado:** BORRADOR — pendiente de revisión del propietario y aprobación legal. No publicar.

El presente Convenio para el Tratamiento de Datos Personales por Cuenta del Responsable (el "Convenio de Encargado") forma parte del Contrato de Prestación de Servicios DentaTrak celebrado entre DentaTrak LLC ("DentaTrak" o el "Encargado") y el Cliente identificado en el registro (el "Responsable"), conforme a la Ley Federal de Protección de Datos Personales en Posesión de los Particulares (la "Ley de Datos").

## 1. Roles y objeto

1.1 Roles. El Cliente es el Responsable del tratamiento de los datos personales contenidos en los Datos del Cliente, incluyendo los datos personales sensibles de sus pacientes (datos de estado de salud presente o futuro, conforme a la fracción VI del artículo 2 de la Ley de Datos). DentaTrak es la persona encargada que, sola o conjuntamente con otras, trata datos personales por cuenta del Responsable (artículo 2, fracción XII, de la Ley de Datos), como consecuencia de la relación jurídica que las vincula para la prestación del Servicio.

1.2 Ámbito. Este Convenio aplica a los datos personales que DentaTrak trate para prestar el Servicio: a) datos personales y datos personales sensibles de pacientes capturados por el Responsable o sus usuarios (nombres, fechas de nacimiento, género, detalles de citas y casos, notas y archivos adjuntos, incluyendo imágenes y escaneos intraorales); b) datos de cuenta y de usuario (nombres, correos electrónicos, roles y registros de actividad/auditoría); y c) datos administrativos del Consultorio.

1.3 Comunicaciones que no son transferencias. Las comunicaciones de datos personales realizadas al Encargado para la prestación del Servicio no constituyen transferencias en términos de la fracción XX del artículo 2 de la Ley de Datos, toda vez que se realizan a la persona encargada del tratamiento por cuenta del Responsable.

## 2. Instrucciones del Responsable y finalidad

2.1 DentaTrak tratará los datos personales únicamente conforme a las instrucciones documentadas del Responsable dadas a través del Contrato, las funciones configuradas del Servicio y las solicitudes escritas del Responsable, salvo exigencia legal en contrario, caso en el cual informará al Responsable salvo prohibición legal.

2.2 Finalidad. DentaTrak tratará los datos personales exclusivamente para prestar, mantener, proteger y soportar el Servicio: hospedaje de expedientes de casos y archivos; gestión de usuarios, roles y permisos autorizados; colaboración con los Colaboradores Externos invitados por el Responsable; operación de las integraciones habilitadas; envío de comunicaciones de cuenta, seguridad y soporte; registros de auditoría y seguridad; respaldos; y generación de exportaciones solicitadas por el Responsable. Los acuerdos entre el Responsable y el Encargado relativos al tratamiento serán acordes con el aviso de privacidad correspondiente.

2.3 Usos prohibidos. DentaTrak no usará los datos personales de pacientes con fines publicitarios, no venderá datos personales y no usará los Datos del Cliente para entrenar modelos de inteligencia artificial de terceros.

## 3. Confidencialidad

3.1 DentaTrak guardará confidencialidad respecto de los datos personales tratados por cuenta del Responsable y establecerá controles o mecanismos para que las personas que intervengan en cualquier fase del tratamiento guarden confidencialidad, obligación que subsistirá aun después de finalizada la relación entre las partes (artículo 20 de la Ley de Datos).

## 4. Medidas de seguridad

4.1 DentaTrak mantendrá medidas de seguridad administrativas, técnicas y físicas que permitan proteger los datos personales contra daño, pérdida, alteración, destrucción o el uso, acceso o tratamiento no autorizado, tomando en cuenta el riesgo existente, las consecuencias posibles para los titulares, la sensibilidad de los datos y el desarrollo tecnológico (artículo 18 de la Ley de Datos), incluyendo: cifrado de datos en tránsito y en reposo; controles de acceso que limitan quién puede consultar los datos del Consultorio; controles de autenticación incluyendo autenticación de dos factores disponible; registros de acceso y auditoría; y revisión periódica de las prácticas de seguridad.

4.2 [OWNER INPUT REQUIRED: confirmar controles adicionales verificables a listar — p. ej. frecuencia/cifrado de respaldos, gestión de vulnerabilidades, pruebas de penetración, políticas de acceso del personal, plan de respuesta a incidentes. No listar controles que DentaTrak no pueda acreditar.]

## 5. Subencargados

5.1 El Responsable autoriza a los siguientes subencargados (personas que tratan datos por cuenta del Encargado), vigentes a la fecha de este borrador. DentaTrak impondrá a cada uno obligaciones de protección de datos congruentes con este Convenio y seguirá siendo responsable de su cumplimiento.

| Subencargado | Función | Ubicación del tratamiento |
|---|---|---|
| Google Cloud Platform (Google) | Hospedaje de la aplicación, base de datos (Cloud SQL), almacenamiento de archivos (Cloud Storage), balanceo de carga | Estados Unidos (us-east1) |
| Stripe, Inc. | Facturación y procesamiento de pagos de la suscripción | Estados Unidos (infraestructura global de Stripe) |
| Resend | Envío de correos electrónicos transaccionales (cuenta, seguridad, soporte) | Estados Unidos |
| OpenAI / Google (proveedor de IA según el entorno) | Función de ayuda "Ask DentaTrak" — procesa preguntas de ayuda, no destinada a datos de pacientes | Estados Unidos |
| Google Analytics / Google Tag Manager | Analítica de uso del sitio y la aplicación | Estados Unidos |
| Microsoft Clarity | Analítica de uso del sitio y la aplicación | Estados Unidos |
| Google (contenidos de YouTube, fuentes/CDN) | Entrega de contenido del sitio de marketing | Estados Unidos / CDN global |
| CDN jsdelivr | Entrega de bibliotecas front-end de la aplicación web | CDN global |

[OWNER INPUT REQUIRED: confirmar que esta lista está completa — revisar cada proveedor que toque datos personales, incluyendo herramientas de soporte, monitoreo de errores, servicios de registro y cualquier proveedor de correo distinto de Resend]

5.2 Las integraciones habilitadas por el Cliente (Open Dental, DS Core, Medit, respaldo en Google Drive) operan bajo instrucciones del Responsable: el Consultorio que conecta un servicio le envía los datos que la integración requiere, y los acuerdos propios del Consultorio con ese proveedor rigen ese tratamiento.

5.3 Cambios. DentaTrak notificará al Responsable cualquier subencargado nuevo o de reemplazo antes de que trate datos personales, con oportunidad razonable de objetar; si la objeción no puede resolverse, el Responsable podrá terminar el Contrato.

5.4 El Encargado no podrá subcontratar el tratamiento a personas distintas de las autorizadas en la cláusula 5.1 sin autorización del Responsable; cualquier subcontratación autorizada quedará sujeta a las mismas obligaciones de este Convenio.

## 6. Tratamiento fuera de México

6.1 Los Datos del Cliente se almacenan y tratan en los Estados Unidos (us-east1). Los datos personales, incluidos los sensibles de pacientes, se encuentran fuera de México y están sujetos al derecho estadounidense, incluidos los requerimientos de acceso legítimos de autoridades gubernamentales de los Estados Unidos. DentaTrak: a) notificará al Responsable cualquier requerimiento legal dirigido a los Datos del Cliente, salvo prohibición legal; b) impugnará requerimientos excesivamente amplios cuando sea razonablemente posible; y c) divulgará únicamente lo que la ley exija.

## 7. Vulneraciones de seguridad

7.1 DentaTrak notificará al Responsable, de forma inmediata y sin demora indebida, cualquier vulneración de seguridad confirmada ocurrida en cualquier fase del tratamiento que afecte de forma significativa los derechos patrimoniales o morales de los titulares (artículo 19 de la Ley de Datos), a fin de que el Responsable pueda informar a los titulares conforme a su propia obligación inmediata de información y tomar las medidas correspondientes.

7.2 La notificación incluirá, en la medida en que se conozca: circunstancias y causa, periodo, categorías y volumen aproximado de datos y titulares afectados, medidas de mitigación aplicadas y un contacto para dudas.

7.3 El Responsable es el obligado a informar las vulneraciones a los titulares afectados en términos del artículo 19 de la Ley de Datos; DentaTrak cooperará razonablemente.

## 8. Derechos ARCO y asistencia

8.1 Tomando en cuenta la naturaleza del Servicio, DentaTrak proporcionará asistencia razonable para que el Responsable pueda atender las solicitudes de los titulares para ejercer sus derechos de acceso, rectificación, cancelación y oposición (derechos ARCO, artículos 21 a 34 de la Ley de Datos), así como la revocación del consentimiento, mediante las funciones de exportación y supresión del Servicio y la atención de solicitudes razonables de soporte. DentaTrak no responderá directamente a un titular sobre los Datos del Cliente salvo instrucción documentada del Responsable o exigencia legal.

## 9. Conservación, devolución y supresión

9.1 DentaTrak conservará los Datos del Cliente mientras el Espacio de Consultorio esté activo y durante el periodo limitado posterior descrito en el Contrato.

9.2 Exportación. El Responsable podrá exportar los Datos del Cliente mediante las funciones de exportación del Servicio durante la vigencia y durante treinta (30) días después de la terminación, o contactando a soporte.

9.3 Supresión y devolución. Concluida la relación jurídica con el Responsable y el periodo de exportación, DentaTrak suprimirá o devolverá los Datos del Cliente según instrucciones del Responsable y posteriormente los suprimirá en un plazo de treinta (30) días, salvo que la conservación sea requerida o permitida por ley o necesaria por seguridad. Las copias residuales en respaldos se eliminan conforme al ciclo de respaldos y permanecen protegidas por este Convenio hasta su supresión. El bloqueo de datos personales, cuando corresponda, se realizará conforme a la fracción III del artículo 2 de la Ley de Datos: los datos se identificarán y conservarán únicamente para determinar posibles responsabilidades, sin que puedan ser objeto de tratamiento, hasta el plazo de prescripción aplicable, tras el cual se procederá a su cancelación. [OWNER INPUT REQUIRED: confirmar ciclo de retención de respaldos y si puede comprometerse un plazo firme]

## 10. Evidencia y cooperación

10.1 A solicitud escrita, con una periodicidad no mayor a una vez por año salvo que un incidente razonablemente lo requiera, DentaTrak proporcionará información que demuestre su cumplimiento de este Convenio — que podrá incluir respuestas escritas a cuestionarios de seguridad, descripciones de las medidas de seguridad y resúmenes de políticas relevantes. [OWNER INPUT REQUIRED: confirmar alcance de auditoría aceptable]

## 11. Reparto de responsabilidades

11.1 El Responsable sigue siendo responsable de la licitud de la recolección y el uso de los datos personales, de sus avisos de privacidad y consentimientos (incluido el consentimiento expreso y por escrito para datos sensibles, artículo 8 de la Ley de Datos) y de las transferencias que efectúe conforme a los artículos 35 y 36 de la Ley de Datos.

11.2 DentaTrak responde por el incumplimiento de este Convenio conforme a los términos de responsabilidad del Contrato. DentaTrak no es responsable de las obligaciones propias del Responsable, incluidos el contenido de sus propios avisos de privacidad y la obtención de consentimientos de los titulares.

## 12. Vigencia

12.1 Este Convenio surte efectos con la aceptación del Contrato y continúa durante la vigencia del Servicio más cualquier periodo posterior necesario para completar la supresión prevista en la cláusula 9.
