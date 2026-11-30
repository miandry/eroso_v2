<?php

namespace Drupal\mz_api_integration\Service;

/**
 * Client HTTP pour l'API Groq (compatible OpenAI, offre gratuite).
 */
class GroqApiClient extends ChatGptApiClient {

  private const GROQ_API_URL = 'https://api.groq.com/openai/v1/chat/completions';

  public function getProviderId(): string {
    return AiProviderSettings::PROVIDER_GROQ;
  }

  protected function getApiUrl(): string {
    return self::GROQ_API_URL;
  }

  protected function getLabel(): string {
    return 'Groq';
  }

  protected function getMissingKeyMessage(): string {
    return 'Clé API Groq non configurée ($settings[mz_groq_api_key] ou mz_api_integration.settings).';
  }

}
