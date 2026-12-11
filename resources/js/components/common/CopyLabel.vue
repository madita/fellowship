<template>
  <v-tooltip bottom>
    <template v-slot:activator="{ props }">
      <div ref="copylabel" class="copylabel animate__faster" v-bind="props" @click.stop.prevent="copy">{{ text }}</div>
    </template>
    <span>{{ tooltip }}</span>
  </v-tooltip>
</template>

<script>
/*
|---------------------------------------------------------------------
| Copy Label Component
|---------------------------------------------------------------------
|
| Text that copies itself when clicked, via `utils/clipboard.js`.
|
*/
import { copyText } from '@/utils/clipboard.js';

export default {
  props: {
    // Text to copy to clipboard
    text: {
      type: String,
      default: ''
    },
    /**
     * CSS animation with animate.css
     * https://animate.style/
     */
    animation: {
      type: String,
      default: 'heartBeat'
    }
  },
  data() {
    return {
      tooltip: this.$t('commonComponents.copy.copy'),
      timeout: null
    }
  },
  beforeUnmount() {
    if (this.timeout) clearTimeout(this.timeout)
  },
  methods: {
    async copy() {
      this.$animate(this.$refs.copylabel, this.animation)

      if (!(await copyText(this.text))) {
        this.$dialog.warning(this.$t('errors.copyFailed'))
        return
      }

      this.tooltip = this.$t('commonComponents.copy.copied')
      this.timeout = setTimeout(() => {
        this.tooltip = this.$t('commonComponents.copy.copy')
      }, 2000)
    }
  }
}
</script>

<style scoped>
.copylabel {
  cursor: pointer;
  display: inline-block;
  border-bottom: 1px dashed;
}
</style>
