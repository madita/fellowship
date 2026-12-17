<template>
  <div
    class="sandbox-editor"
    :class="{
      'sandbox-editor--focus': isFullscreen,
      'sandbox-editor--dim': isFullscreen && chromeDim,
    }"
  >
    <!-- Header -->
    <div class="sandbox-header">
      <div class="sandbox-info">
        <v-btn
          v-if="isFullscreen"
          variant="tonal"
          color="primary"
          size="small"
          @click="$emit('toggle-fullscreen')"
        >
          <v-icon start>mdi-fullscreen-exit</v-icon>
          {{ $t('sandbox.editor.exitFullscreen') }}
          <v-tooltip activator="parent" location="bottom">{{ $t('sandbox.editor.exitFullscreenHint') }}</v-tooltip>
        </v-btn>
        <v-btn
          v-else
          icon
          variant="text"
          size="small"
          @click="$emit('toggle-fullscreen')"
        >
          <v-icon>mdi-fullscreen</v-icon>
          <v-tooltip activator="parent" location="bottom">{{ $t('sandbox.editor.focusModeHint') }}</v-tooltip>
        </v-btn>

        <v-text-field
          v-if="canEdit && isEditingTitle"
          v-model="editableTitle"
          variant="underlined"
          density="compact"
          hide-details
          autofocus
          class="title-input"
          :loading="savingTitle"
          :disabled="savingTitle"
          @blur="saveTitle"
          @keyup.enter="saveTitle"
        />
        <h2 v-else @click="startEditTitle" :class="['sandbox-title text-h6', { editable: canEdit }]">
          {{ sandbox?.title || $t('sandbox.editor.untitled') }}
        </h2>

        <v-chip
          :color="visibilityColor"
          variant="tonal"
          size="small"
          :prepend-icon="visibilityIcon"
        >
          {{ sandbox?.visibility }}
        </v-chip>
      </div>

      <div class="sandbox-actions">
        <!-- Collaborators avatars -->
        <div v-if="activeUsers.length" class="collaborators">
          <div
            v-for="u in activeUsers"
            :key="u.id"
            class="collaborator-wrapper"
          >
            <UserAvatar :user="u" size="32" />
          </div>
        </div>

        <!-- Comments toggle -->
        <v-badge
          :content="threadCount"
          :model-value="threadCount > 0"
          color="primary"
          offset-x="2"
          offset-y="2"
        >
          <v-btn
            icon
            variant="text"
            size="small"
            :color="showComments ? 'primary' : undefined"
            @click="toggleComments"
          >
            <v-icon>mdi-comment-text-multiple-outline</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('sandbox.editor.comments') }}</v-tooltip>
          </v-btn>
        </v-badge>

        <!-- Action buttons -->
        <v-btn
          v-if="canEdit"
          variant="tonal"
          size="small"
          :loading="saving"
          @click="saveVersion"
        >
          <v-icon start>mdi-content-save-outline</v-icon>
          {{ $t('sandbox.editor.saveVersion') }}
        </v-btn>

        <v-btn
          icon
          variant="text"
          size="small"
          @click="showVersions = true"
        >
          <v-icon>mdi-history</v-icon>
          <v-tooltip activator="parent" location="bottom">{{ $t('sandbox.editor.history') }}</v-tooltip>
        </v-btn>

        <v-btn
          v-if="canManage"
          icon
          variant="text"
          size="small"
          @click="showSettings = true"
        >
          <v-icon>mdi-cog-outline</v-icon>
          <v-tooltip activator="parent" location="bottom">{{ $t('sandbox.editor.settings') }}</v-tooltip>
        </v-btn>

        <v-btn
          v-if="canManage"
          color="primary"
          variant="tonal"
          size="small"
          @click="showCollaborators = true"
        >
          <v-icon start>mdi-share-variant-outline</v-icon>
          {{ $t('sandbox.editor.share') }}
        </v-btn>
      </div>
    </div>

    <!-- Connection status (only when collaboration is active) -->
    <v-banner
      v-if="collaborationActive && !connected"
      color="warning"
      density="compact"
      icon="mdi-loading mdi-spin"
      class="connection-banner"
    >
      {{ $t('sandbox.editor.connecting') }}
    </v-banner>

    <!-- Everything the editor can do, in one row above the page -->
    <editor-toolbar
      v-if="editor && canEdit"
      :editor="editor"
      mode="full"
      class="sandbox-toolbar"
      @link="inserts?.openLink()"
      @image="inserts?.openMedia()"
      @footnote="inserts?.openFootnote()"
    />

    <!-- Editor area with comments panel -->
    <div class="editor-area">
      <!-- Editor -->
      <div class="editor-container" :class="{ readonly: !canEdit }">
        <editor-content :editor="editor" class="editor-content" />

        <!-- The notes themselves, under the text they belong to -->
        <ol v-if="footnoteList.length" class="footnote-list">
          <li v-for="note in footnoteList" :key="note.pos" class="footnote-list__item">
            <span v-if="note.html" class="footnote-list__text" v-html="note.html" />
            <span v-else class="footnote-list__text footnote-list__text--empty">
              {{ $t('editor.footnoteEmpty') }}
            </span>
            <button
              type="button"
              class="footnote-list__jump"
              :title="$t('editor.footnoteGoTo')"
              @click="goToFootnote(note)"
            >
              <v-icon size="14">mdi-arrow-up-left</v-icon>
            </button>
          </li>
        </ol>
      </div>

      <!-- Comments Panel -->
      <SandboxComments
        v-if="sandbox"
        ref="commentsPanel"
        :visible="showComments"
        :sandbox="sandbox"
        :editor="editor"
        :can-edit="canEdit"
        :current-user-id="currentUser?.user?.id || currentUser?.id"
        @close="showComments = false"
        @thread-created="onThreadCreated"
        @thread-deleted="onThreadDeleted"
      />
    </div>

    <!-- How long you have been writing, and how far you have got -->
    <writing-session-bar
      v-if="isFullscreen && editor"
      :words="words"
      :session-words="sessionWords"
      :elapsed="elapsed"
      :idle="sessionIdle"
      :target="target"
      :progress="progress"
      :reached="reached"
      :pace="pace"
      @update:target="setTarget"
      @reset="resetSession"
    />

    <!-- Floating menu for formatting -->
    <bubble-menu
      v-if="editor && canEdit"
      :editor="editor"
      :tippy-options="{ duration: 150, maxWidth: 'none' }"
      class="sandbox-bubble-menu"
    >
      <v-btn-group density="compact" variant="flat" color="surface-variant" rounded="lg">
        <v-btn
          size="small"
          :variant="editor.isActive('bold') ? 'elevated' : 'flat'"
          :color="editor.isActive('bold') ? 'primary' : 'surface-variant'"
          @click="editor.chain().focus().toggleBold().run()"
        >
          <v-icon size="18">mdi-format-bold</v-icon>
          <v-tooltip activator="parent" location="bottom">Bold</v-tooltip>
        </v-btn>
        <v-btn
          size="small"
          :variant="editor.isActive('italic') ? 'elevated' : 'flat'"
          :color="editor.isActive('italic') ? 'primary' : 'surface-variant'"
          @click="editor.chain().focus().toggleItalic().run()"
        >
          <v-icon size="18">mdi-format-italic</v-icon>
          <v-tooltip activator="parent" location="bottom">Italic</v-tooltip>
        </v-btn>
        <v-btn
          size="small"
          :variant="editor.isActive('strike') ? 'elevated' : 'flat'"
          :color="editor.isActive('strike') ? 'primary' : 'surface-variant'"
          @click="editor.chain().focus().toggleStrike().run()"
        >
          <v-icon size="18">mdi-format-strikethrough</v-icon>
          <v-tooltip activator="parent" location="bottom">Strikethrough</v-tooltip>
        </v-btn>
        <v-btn
          size="small"
          :variant="editor.isActive('heading', { level: 2 }) ? 'elevated' : 'flat'"
          :color="editor.isActive('heading', { level: 2 }) ? 'primary' : 'surface-variant'"
          @click="editor.chain().focus().toggleHeading({ level: 2 }).run()"
        >
          <v-icon size="18">mdi-format-header-2</v-icon>
          <v-tooltip activator="parent" location="bottom">Heading</v-tooltip>
        </v-btn>
        <v-btn
          size="small"
          :variant="editor.isActive('bulletList') ? 'elevated' : 'flat'"
          :color="editor.isActive('bulletList') ? 'primary' : 'surface-variant'"
          @click="editor.chain().focus().toggleBulletList().run()"
        >
          <v-icon size="18">mdi-format-list-bulleted</v-icon>
          <v-tooltip activator="parent" location="bottom">Bullet list</v-tooltip>
        </v-btn>
        <v-btn
          size="small"
          :variant="editor.isActive('orderedList') ? 'elevated' : 'flat'"
          :color="editor.isActive('orderedList') ? 'primary' : 'surface-variant'"
          @click="editor.chain().focus().toggleOrderedList().run()"
        >
          <v-icon size="18">mdi-format-list-numbered</v-icon>
          <v-tooltip activator="parent" location="bottom">Numbered list</v-tooltip>
        </v-btn>
        <v-btn
          size="small"
          :variant="editor.isActive('blockquote') ? 'elevated' : 'flat'"
          :color="editor.isActive('blockquote') ? 'primary' : 'surface-variant'"
          @click="editor.chain().focus().toggleBlockquote().run()"
        >
          <v-icon size="18">mdi-format-quote-close</v-icon>
          <v-tooltip activator="parent" location="bottom">Quote</v-tooltip>
        </v-btn>
        <v-btn
          size="small"
          :variant="editor.isActive('codeBlock') ? 'elevated' : 'flat'"
          :color="editor.isActive('codeBlock') ? 'primary' : 'surface-variant'"
          @click="editor.chain().focus().toggleCodeBlock().run()"
        >
          <v-icon size="18">mdi-code-tags</v-icon>
          <v-tooltip activator="parent" location="bottom">Code block</v-tooltip>
        </v-btn>

        <v-divider vertical class="mx-1 my-1" />

        <v-btn
          size="small"
          color="surface-variant"
          @click="addComment"
        >
          <v-icon size="18">mdi-comment-plus-outline</v-icon>
          <v-tooltip activator="parent" location="bottom">Add comment</v-tooltip>
        </v-btn>
      </v-btn-group>
    </bubble-menu>

    <!-- Settings Modal -->
    <SandboxSettings
      v-if="showSettings"
      :sandbox="sandbox"
      @close="showSettings = false"
      @updated="onSettingsUpdated"
    />

    <!-- Collaborators Modal -->
    <SandboxCollaborators
      v-if="showCollaborators"
      :sandbox="sandbox"
      @close="showCollaborators = false"
      @updated="loadSandbox"
    />

    <editor-insert-dialogs ref="inserts" :editor="editor" />

    <!-- Version History Sidebar -->
    <SandboxVersions
      v-if="showVersions"
      :sandbox="sandbox"
      :current-content="editor ? editor.getHTML() : ''"
      @close="showVersions = false"
      @restore="onVersionRestore"
    />
  </div>
</template>

<script>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { Editor, EditorContent, BubbleMenu } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Collaboration from '@tiptap/extension-collaboration'
import CollaborationCursor from '@tiptap/extension-collaboration-cursor'
import Link from '@tiptap/extension-link'
import Image from '@tiptap/extension-image'
import CharacterCount from '@tiptap/extension-character-count'
import Table from '@tiptap/extension-table'
import TableCell from '@tiptap/extension-table-cell'
import TableHeader from '@tiptap/extension-table-header'
import TableRow from '@tiptap/extension-table-row'
import * as Y from 'yjs'
import { WebsocketProvider } from 'y-websocket'
import axios from 'axios'
import CommentMark from './extensions/CommentMark.js'
import Footnote from '@/components/common/tiptap/extensions/Footnote.js'
import { collectFootnotes, noteDisplayHtml } from '@/utils/footnotes.js'
import { useWritingSession } from '@/composables/useWritingSession.js'
import WritingSessionBar from './WritingSessionBar.vue'
import EditorToolbar from '@/components/common/tiptap/EditorToolbar.vue'
import EditorInsertDialogs from '@/components/common/tiptap/EditorInsertDialogs.vue'
import SandboxSettings from './SandboxSettings.vue'
import SandboxCollaborators from './SandboxCollaborators.vue'
import SandboxVersions from './SandboxVersions.vue'
import SandboxComments from './SandboxComments.vue'
import UserAvatar from '../common/UserAvatar.vue'
import colourHelper from '@/utils/colour.js'
import { useSettingsStore } from '@/store/settingStore.js'
import { useDialog } from '@/composables/useDialog.js'

function getUserColor(user) {
  if (user?.colour) return user.colour
  const seed = user?.username?.length || user?.id || 0
  return colourHelper.randomBackgroundColor(seed, null)
}

export default {
  name: 'SandboxEditor',

  components: {
    EditorContent,
    BubbleMenu,
    EditorToolbar,
    EditorInsertDialogs,
    SandboxSettings,
    SandboxCollaborators,
    SandboxVersions,
    SandboxComments,
    UserAvatar,
    WritingSessionBar,
  },

  props: {
    uuid: {
      type: String,
      required: true,
    },
    isFullscreen: {
      type: Boolean,
      default: false,
    },
  },

  emits: ['toggle-fullscreen'],

  setup(props) {
    const { t } = useI18n()
    const dialog = useDialog()
    const settingsStore = useSettingsStore()
    const sandbox = ref(null)
    const editor = ref(null)
    const inserts = ref(null)
    /*
     * Counted up on every change to the text, because the list of notes is
     * read out of the document itself and nothing else tells it to look again.
     */
    const docVersion = ref(0)
    const connected = ref(false)
    const saving = ref(false)
    const savingTitle = ref(false)
    const canEdit = ref(false)
    const canManage = ref(false)
    const activeUsers = ref([])
    const showSettings = ref(false)
    const showCollaborators = ref(false)
    const showVersions = ref(false)
    const showComments = ref(false)
    const isEditingTitle = ref(false)
    const editableTitle = ref('')
    const currentUser = ref(null)
    const commentsPanel = ref(null)
    const threadCount = ref(0)
    const collaborationActive = ref(false)

    let ydoc = null
    let provider = null
    let echoChannel = null
    let autoSaveInterval = null
    let pendingRestoreContent = null
    // Auto-save reports a failure once, not on every tick
    let autoSaveErrorShown = false

    const visibilityColor = computed(() => {
      const map = { private: 'error', members: 'warning', public: 'success' }
      return map[sandbox.value?.visibility] || 'default'
    })

    const visibilityIcon = computed(() => {
      const map = { private: 'mdi-lock', members: 'mdi-account-group', public: 'mdi-earth' }
      return map[sandbox.value?.visibility] || 'mdi-file'
    })

    const loadCurrentUser = async () => {
      try {
        const response = await axios.get('/api/user')
        currentUser.value = response.data
      } catch (error) {
        currentUser.value = null
      }
    }

    const loadSandbox = async () => {
      try {
        const response = await axios.get(`/api/sandbox/${props.uuid}`)
        sandbox.value = response.data.sandbox
        canEdit.value = response.data.canEdit
        canManage.value = response.data.canManage

        initializeEditor()
        initializeEcho()
        loadThreadCount()
      } catch (error) {
        console.error('Failed to load sandbox:', error)
      }
    }

    const loadThreadCount = async () => {
      try {
        const response = await axios.get(`/api/sandbox/${sandbox.value.uuid}/threads`)
        threadCount.value = response.data.threads.filter(t => !t.resolved_at).length
      } catch (error) {
        // Ignore
      }
    }

    /**
     * What a sandbox page can hold, on top of whatever keeps its history:
     * links, pictures, tables and footnotes, so the row of controls above
     * offers everything the full editor offers elsewhere.
     */
    const documentExtensions = (base) => [
      ...base,
      Link.configure({
        openOnClick: false,
        HTMLAttributes: { class: 'editor-link' },
      }),
      Image.configure({
        inline: false,
        allowBase64: true,
      }),
      Table.configure({
        resizable: true,
      }),
      TableRow,
      TableHeader,
      TableCell,
      CharacterCount,
      Footnote.configure({
        onEdit: target => inserts.value?.openFootnote(target),
      }),
      CommentMark,
    ]

    /* The counts come from the editor's own tally, re-read on every change */
    const words = computed(() => {
      docVersion.value

      return editor.value?.storage?.characterCount?.words?.() || 0
    })

    /*
     * The session is kept per sandbox, so a target set for a chapter is still
     * there tomorrow, and switching documents does not inherit yesterday's goal.
     */
    const session = useWritingSession(words, { storageKey: props.uuid })

    /*
     * In focus mode the chrome fades once you start typing and comes back when
     * the pointer moves — it waits for a deliberate move rather than guessing
     * from a pause, so it never flickers between two keystrokes.
     */
    const chromeDim = ref(false)
    const wakeChrome = () => { chromeDim.value = false }

    /*
     * The first keystroke draws the starting line, and it is drawn before the
     * count is re-read: what the word count still holds at this moment is the
     * document as it stood when the writing began.
     */
    let sessionStarted = false

    const onDocumentChanged = () => {
      if (!sessionStarted) {
        session.markStart()
        session.start()
        sessionStarted = true
      }

      docVersion.value += 1
      session.markActivity()

      if (props.isFullscreen) chromeDim.value = true
    }

    /* Every note in the document, in the order they are written */
    const footnoteList = computed(() => {
      docVersion.value
      const doc = editor.value?.state?.doc

      return doc
        ? collectFootnotes(doc).map(note => ({ ...note, html: noteDisplayHtml(note.text) }))
        : []
    })

    /* From a note at the foot of the page back to its marker in the text */
    const goToFootnote = (note) => {
      if (!editor.value) return

      editor.value.chain().focus().setNodeSelection(note.pos).scrollIntoView().run()
    }

    const initializeEditorWithoutCollaboration = () => {
      collaborationActive.value = false
      connected.value = true

      editor.value = new Editor({
        editable: canEdit.value,
        content: pendingRestoreContent || sandbox.value.content || '',
        extensions: documentExtensions([StarterKit]),
        onUpdate: onDocumentChanged,
      })

      pendingRestoreContent = null

      if (canEdit.value) {
        autoSaveInterval = setInterval(() => {
          saveContent(false)
        }, 30000)
      }
    }

    const initializeEditor = () => {
      const collaborationEnabled = settingsStore.sandboxCollaborationEnabled

      if (!collaborationEnabled) {
        initializeEditorWithoutCollaboration()
        return
      }

      // Try collaborative mode with WebSocket fallback
      ydoc = new Y.Doc()

      const wsUrl = import.meta.env.VITE_YJS_WS_URL || 'ws://localhost:1234'
      const roomName = `sandbox-${sandbox.value.id}`

      provider = new WebsocketProvider(wsUrl, roomName, ydoc, {
        connect: true,
        maxBackoffTime: 2500,
      })

      const userObj = currentUser.value?.user || currentUser.value || {}
      const userName = userObj.name || userObj.username || 'Anonymous'
      const cursorColor = getUserColor(userObj)

      collaborationActive.value = true

      editor.value = new Editor({
        editable: canEdit.value,
        extensions: documentExtensions([
          // Yjs keeps the history for everyone at once
          StarterKit.configure({
            history: false,
          }),
          Collaboration.configure({
            document: ydoc,
          }),
          CollaborationCursor.configure({
            provider,
            user: {
              name: userName,
              color: cursorColor,
            },
          }),
        ]),
        onUpdate: onDocumentChanged,
      })

      // Track whether WS actually connected at least once
      let wsEverConnected = false

      // Fall back to non-collaborative mode if WS never connects
      let wsConnectionTimeout = setTimeout(() => {
        if (!wsEverConnected) {
          console.warn('[Sandbox] Yjs WebSocket never connected, falling back to local editing')
          if (provider) { provider.destroy(); provider = null }
          if (ydoc) { ydoc.destroy(); ydoc = null }
          if (editor.value) { editor.value.destroy(); editor.value = null }
          initializeEditorWithoutCollaboration()
        }
      }, 5000)

      provider.on('status', ({ status }) => {
        if (status === 'connected') {
          wsEverConnected = true
          connected.value = true
          clearTimeout(wsConnectionTimeout)
        } else {
          connected.value = false
        }
      })

      provider.on('synced', (isSynced) => {
        // y-websocket v3 emits (boolean), not ({ synced })
        const synced = typeof isSynced === 'boolean' ? isSynced : isSynced?.synced ?? isSynced
        if (synced) {
          if (pendingRestoreContent) {
            editor.value.commands.setContent(pendingRestoreContent)
            pendingRestoreContent = null
            saveContent(false)
          } else {
            const yXmlFragment = ydoc.getXmlFragment('default')
            if (yXmlFragment.length === 0 && sandbox.value.content) {
              editor.value.commands.setContent(sandbox.value.content)
            }
          }
        }
      })

      if (canEdit.value) {
        autoSaveInterval = setInterval(() => {
          saveContent(false)
        }, 30000)
      }
    }

    const initializeEcho = () => {
      if (!window.Echo) return

      const channelName = `sandbox.${sandbox.value.id}`

      echoChannel = window.Echo.join(channelName)
        .here((users) => {
          const seen = new Set()
          activeUsers.value = users
            .filter(u => {
              if (u.id === currentUser.value?.user?.id) return false
              if (seen.has(u.id)) return false
              seen.add(u.id)
              return true
            })
            .map(u => ({
              id: u.id,
              username: u.username || u.name,
              name: u.name,
              avatar: u.avatar,
              initials: u.initials,
            }))
        })
        .joining((user) => {
          if (user.id === currentUser.value?.user?.id) return
          if (activeUsers.value.some(u => u.id === user.id)) return
          activeUsers.value.push({
            id: user.id,
            username: user.username || user.name,
            name: user.name,
            avatar: user.avatar,
            initials: user.initials,
          })
        })
        .leaving((user) => {
          activeUsers.value = activeUsers.value.filter(u => u.id !== user.id)
        })
    }

    const saveContent = async (createVersion = false) => {
      if (!canEdit.value || !editor.value) return
      if (createVersion && saving.value) return

      saving.value = true
      try {
        await axios.post(`/api/sandbox/${sandbox.value.uuid}/state`, {
          content: editor.value.getHTML(),
          createVersion,
        })
        autoSaveErrorShown = false
        if (createVersion) {
          await dialog.success(t('sandbox.editor.versionSaved'))
        }
      } catch (error) {
        console.error('Failed to save content:', error)
        if (createVersion) {
          await dialog.requestError(error, t('sandbox.editor.saveFailed'))
        } else if (!autoSaveErrorShown) {
          autoSaveErrorShown = true
          await dialog.error(t('sandbox.editor.autoSaveFailed'))
        }
      } finally {
        saving.value = false
      }
    }

    const saveVersion = () => saveContent(true)

    const startEditTitle = () => {
      if (!canEdit.value) return
      isEditingTitle.value = true
      editableTitle.value = sandbox.value.title
    }

    const saveTitle = async () => {
      // Enter and blur both land here; only the first call runs the request
      if (!isEditingTitle.value || savingTitle.value) return

      if (editableTitle.value === sandbox.value.title) {
        isEditingTitle.value = false
        return
      }

      let failure = null
      savingTitle.value = true
      try {
        await axios.put(`/api/sandbox/${sandbox.value.uuid}`, {
          title: editableTitle.value,
        })
        sandbox.value.title = editableTitle.value
      } catch (error) {
        console.error('Failed to save title:', error)
        failure = error
      } finally {
        savingTitle.value = false
        isEditingTitle.value = false
      }

      if (failure) {
        await dialog.requestError(failure, t('sandbox.editor.titleSaveFailed'))
      }
    }

    const toggleComments = () => {
      showComments.value = !showComments.value
    }

    const addComment = () => {
      if (!editor.value) return
      const { from, to } = editor.value.state.selection
      if (from === to) return

      const quote = editor.value.state.doc.textBetween(from, to, ' ')
      editor.value.commands.setComment('pending')

      showComments.value = true
      setTimeout(() => {
        commentsPanel.value?.startNewThread(quote)
      }, 100)
    }

    const onThreadCreated = (thread) => {
      threadCount.value++
    }

    const onThreadDeleted = (thread) => {
      if (!thread.resolved_at) {
        threadCount.value = Math.max(0, threadCount.value - 1)
      }
    }

    const onSettingsUpdated = (updatedSandbox) => {
      sandbox.value = { ...sandbox.value, ...updatedSandbox }
      showSettings.value = false
    }

    const onVersionRestore = async (content) => {
      // Stop autosave before tearing down
      if (autoSaveInterval) { clearInterval(autoSaveInterval); autoSaveInterval = null }
      if (provider) { provider.destroy(); provider = null }
      if (ydoc) { ydoc.destroy(); ydoc = null }
      if (editor.value) { editor.value.destroy(); editor.value = null }

      sandbox.value.content = content
      pendingRestoreContent = content
      initializeEditor()
      showVersions.value = false
    }

    /* Entering focus mode hands over the cursor and starts the clock */
    watch(() => props.isFullscreen, (open) => {
      chromeDim.value = false

      if (open) {
        session.start()
        editor.value?.commands.focus()
      }
    })

    onMounted(async () => {
      window.addEventListener('mousemove', wakeChrome)
      await loadCurrentUser()
      // Ensure app settings are loaded before initializing (collaboration check depends on it)
      if (!settingsStore.settingsLoaded) {
        await settingsStore.fetchAppSettings()
      }
      await loadSandbox()
    })

    onUnmounted(() => {
      window.removeEventListener('mousemove', wakeChrome)
      saveContent(false)
      if (autoSaveInterval) clearInterval(autoSaveInterval)
      if (provider) provider.destroy()
      if (ydoc) ydoc.destroy()
      if (editor.value) editor.value.destroy()
      if (echoChannel && sandbox.value) window.Echo.leave(`sandbox.${sandbox.value.id}`)
    })

    return {
      sandbox,
      editor,
      inserts,
      footnoteList,
      goToFootnote,
      words,
      chromeDim,
      /* The writing session, flattened so the template reads plainly */
      sessionWords: session.sessionWords,
      elapsed: session.elapsed,
      sessionIdle: session.idle,
      target: session.target,
      progress: session.progress,
      reached: session.reached,
      pace: session.pace,
      setTarget: session.setTarget,
      resetSession: session.reset,
      connected,
      saving,
      savingTitle,
      canEdit,
      canManage,
      activeUsers,
      showSettings,
      showCollaborators,
      showVersions,
      showComments,
      isEditingTitle,
      editableTitle,
      currentUser,
      commentsPanel,
      threadCount,
      collaborationActive,
      visibilityColor,
      visibilityIcon,
      loadSandbox,
      saveVersion,
      startEditTitle,
      saveTitle,
      toggleComments,
      addComment,
      onThreadCreated,
      onThreadDeleted,
      onSettingsUpdated,
      onVersionRestore,
    }
  },
}
</script>

<style lang="scss" scoped>
.sandbox-editor {
  display: flex;
  flex-direction: column;
  height: 100%;
  background: rgb(var(--v-theme-background));
}

.sandbox-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 0.5rem 1rem;
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgb(var(--v-theme-surface));
  gap: 1rem;
  flex-wrap: wrap;
}

.sandbox-info {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  min-width: 0;
  flex: 1;
}

.sandbox-title {
  margin: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;

  &.editable {
    cursor: pointer;
    &:hover {
      color: rgb(var(--v-theme-primary));
    }
  }
}

.title-input {
  max-width: 300px;
}

.sandbox-actions {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  flex-shrink: 0;
}

.collaborators {
  display: flex;
  align-items: center;
  margin-right: 0.25rem;

  .collaborator-wrapper {
    position: relative;
    margin-left: -8px;

    &:first-child {
      margin-left: 0;
    }
  }
}

.connection-banner {
  flex-shrink: 0;
}

/*
 * Focus mode: a narrower column, bigger type and more air, so what is left on
 * screen is the text and the one line of numbers under it.
 */
.sandbox-editor--focus {
  .editor-container {
    max-width: 760px;
    padding: 3.5rem 2.5rem 5rem;
  }

  :deep(.ProseMirror) {
    font-size: 1.0625rem;
    line-height: 1.85;
  }
}

.sandbox-header,
.sandbox-toolbar {
  transition: opacity 0.4s ease;
}

.sandbox-editor--dim {
  .sandbox-header,
  .sandbox-toolbar {
    opacity: 0.2;

    &:hover,
    &:focus-within {
      opacity: 1;
    }
  }
}

.editor-area {
  flex: 1;
  position: relative;
  overflow: hidden;
  display: flex;
}

.editor-container {
  flex: 1;
  padding: 2rem;
  max-width: 900px;
  width: 100%;
  overflow-y: auto;
  /*border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;*/
  /*background: rgb(var(--v-theme-surface));*/

  &.readonly {
    .editor-content {
      cursor: default;
    }
  }
}

/* The foot of the page: a rule, then the notes, the way print does it */
.footnote-list {
  margin: 2.5rem 0 0;
  padding: 1rem 0 0 1.5rem;
  border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  font-size: 0.875rem;
  line-height: 1.6;

  &__item {
    margin-bottom: 0.35rem;

    &::marker {
      color: rgb(var(--v-theme-primary));
    }
  }

  &__text {
    :deep(p) {
      display: inline;
      margin: 0;
    }
  }

  &__text--empty {
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    font-style: italic;
  }

  &__jump {
    margin-left: 0.35rem;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    cursor: pointer;

    &:hover {
      color: rgb(var(--v-theme-primary));
    }
  }
}

.editor-content {
  min-height: 500px;

  :deep(.ProseMirror) {
    outline: none;
    min-height: 500px;

    &:focus,
    &:focus-visible {
      outline: none;
    }

    > * + * {
      margin-top: 0.75em;
    }

    h1, h2, h3 {
      line-height: 1.1;
    }

    code {
      background-color: rgba(var(--v-theme-on-surface), 0.08);
      color: rgb(var(--v-theme-on-surface));
      padding: 0.2em 0.4em;
      border-radius: 4px;
      font-size: 0.9em;
    }

    pre {
      background: #1e1e1e;
      color: #d4d4d4;
      padding: 0.75rem 1rem;
      border-radius: 8px;
      overflow-x: auto;

      code {
        color: inherit;
        padding: 0;
        background: none;
        font-size: inherit;
      }
    }

    blockquote {
      border-left: 3px solid rgb(var(--v-theme-primary));
      padding-left: 1rem;
      color: rgba(var(--v-theme-on-surface), 0.7);
    }

    table {
      border-collapse: collapse;
      table-layout: fixed;
      width: 100%;
      margin: 1rem 0;

      td, th {
        min-width: 1em;
        border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
        padding: 8px 12px;
        vertical-align: top;
      }

      th {
        font-weight: 600;
        text-align: left;
        background: rgba(var(--v-theme-on-surface), 0.04);
      }
    }

    .tableWrapper {
      overflow-x: auto;
    }

    img {
      max-width: 100%;
      height: auto;
      border-radius: 8px;
    }

    .editor-link {
      color: rgb(var(--v-theme-primary));
      text-decoration: underline;
      text-underline-offset: 2px;
    }

    .footnote-ref {
      display: inline-block;
      min-width: 1.25em;
      padding: 0 0.2em;
      margin: 0 1px;
      border-radius: 4px;
      background: rgba(var(--v-theme-primary), 0.14);
      color: rgb(var(--v-theme-primary));
      font-size: 0.7em;
      font-weight: 700;
      line-height: 1.5;
      text-align: center;
      vertical-align: super;
      cursor: pointer;

      &:hover {
        background: rgba(var(--v-theme-primary), 0.3);
      }

      &.ProseMirror-selectednode {
        background: rgb(var(--v-theme-primary));
        color: rgb(var(--v-theme-on-primary));
      }
    }

    // Comment highlight mark
    .comment-highlight {
      background-color: rgba(255, 212, 0, 0.2);
      border-bottom: 2px solid rgba(255, 212, 0, 0.5);
      cursor: pointer;
      transition: background-color 0.15s;
      padding: 1px 0;

      &:hover {
        background-color: rgba(255, 212, 0, 0.4);
      }
    }

    // Collaboration cursors
    .collaboration-cursor__caret {
      position: relative;
      margin-left: -1px;
      margin-right: -1px;
      border-left: 1px solid;
      border-right: 1px solid;
      word-break: normal;
      pointer-events: none;
    }

    .collaboration-cursor__label {
      position: absolute;
      top: -1.4em;
      left: -1px;
      font-size: 12px;
      font-style: normal;
      font-weight: 600;
      line-height: normal;
      user-select: none;
      color: white;
      padding: 0.1rem 0.3rem;
      border-radius: 3px 3px 3px 0;
      white-space: nowrap;
    }
  }
}
</style>

<!-- Non-scoped styles for the bubble menu (teleported to document.body by Tippy.js) -->
<style lang="scss">
.sandbox-bubble-menu {
  .v-btn-group {
    box-shadow: 0 4px 16px rgba(0, 0, 0, 0.24);
  }
}
</style>
